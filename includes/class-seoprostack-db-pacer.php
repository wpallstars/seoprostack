<?php
/**
 * Per-UID sliding-window database connection pacer for SEO Pro Stack's
 * Database connections feature.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 * @since 1.3.243
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-seoprostack-db-lock-io.php';
require_once __DIR__ . '/class-seoprostack-db-stats.php';

final class SEOProStack_Db_Pacer {

    /** Sliding window length in seconds (slightly over 1 s for clock jitter). */
    const DEFAULT_WINDOW = 1.05;

    /** Default maximum wait for web requests, in seconds. */
    const DEFAULT_WEB_MAX_WAIT = 6.0;

    /** Default maximum wait for CLI / cron processes, in seconds. */
    const DEFAULT_CLI_MAX_WAIT = 12.0;

    /** File prefix for the per-UID timestamp ring in the system temp directory. */
    const PACE_PREFIX = 'seoprostack-db-pace-';

    /**
     * Wait for a slot in the per-UID sliding window and record this new
     * connection attempt. Fails open (returns 0.0) if pacing is disabled or
     * the system temp folder cannot be used. Never holds flock() while sleeping.
     *
     * @param int   $limit    Maximum new connections per window (<= 0 disables).
     * @param float $window   Sliding window length in seconds.
     * @param float $max_wait Maximum time to wait before proceeding anyway, in seconds.
     * @return float Total milliseconds spent waiting (0.0 when no wait was needed).
     */
    public static function acquire($limit, $window = self::DEFAULT_WINDOW, $max_wait = self::DEFAULT_WEB_MAX_WAIT) {
        $limit = (int) $limit;
        $path  = $limit > 0 ? self::pace_path() : '';
        if ('' === $path) {
            return 0.0;
        }
        $window   = max(0.1, (float) $window);
        $started  = microtime(true);
        $deadline = $started + max(0.0, (float) $max_wait);
        $slept    = false;

        while (true) {
            $wait = self::try_claim_slot($path, $limit, $window, $deadline);
            if ($wait <= 0.0) {
                if (!$slept) {
                    return 0.0;
                }
                $waited = (microtime(true) - $started) * 1000.0;
                return $waited >= 1.0 ? round($waited, 2) : 0.0;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining > 0.0) {
                $sleep_us = (int) (min(max($wait, 0.01), $remaining) * 1000000.0) + self::jitter_us(5000, 25000);
                usleep(max(1000, $sleep_us));
                $slept = true;
            }
        }
    }

    /**
     * Record a new connection opened without pre-acquiring a slot.
     *
     * @param int   $limit  Configured per-window limit (<= 0 disables).
     * @param float $window Sliding window length in seconds.
     */
    public static function record($limit, $window = self::DEFAULT_WINDOW) {
        $limit = (int) $limit;
        $path  = $limit > 0 ? self::pace_path() : '';
        $fh    = '' !== $path ? SEOProStack_Db_Lock_Io::open_locked($path) : null;
        if (null === $fh) {
            return;
        }
        $now     = microtime(true);
        $times   = self::read_window($fh, $now, max(0.1, (float) $window));
        $times[] = $now;
        self::write_window($fh, self::trim_window($times, $limit));
        SEOProStack_Db_Lock_Io::close_locked($fh);
    }

    /**
     * Count new connections currently recorded inside the active sliding window.
     *
     * @param float $window Sliding window length in seconds.
     * @return int
     */
    public static function active_count($window = self::DEFAULT_WINDOW) {
        $path = self::pace_path();
        $fh   = '' !== $path && is_file($path) ? SEOProStack_Db_Lock_Io::open_locked($path) : null;
        if (null === $fh) {
            return 0;
        }
        $count = count(self::read_window($fh, microtime(true), max(0.1, (float) $window)));
        SEOProStack_Db_Lock_Io::close_locked($fh);
        return $count;
    }

    /**
     * Path of the per-UID pacing file, or '' if unavailable.
     *
     * @return string
     */
    public static function pace_path() {
        return SEOProStack_Db_Lock_Io::temp_file(self::PACE_PREFIX . SEOProStack_Db_Lock_Io::uid() . '.dat');
    }

    /**
     * Random microsecond jitter without requiring WordPress functions.
     *
     * @param int $min Minimum microseconds.
     * @param int $max Maximum microseconds.
     * @return int
     */
    public static function jitter_us($min, $max) {
        $min = max(0, (int) $min);
        $max = max($min, (int) $max);
        try {
            return random_int($min, $max);
        } catch (\Throwable $e) {
            return $min;
        }
    }

    /**
     * Try once under flock to claim a slot in the sliding window.
     *
     * @param string $path     Per-UID pace file path.
     * @param int    $limit    Maximum new connections per window.
     * @param float  $window   Sliding window length in seconds.
     * @param float  $deadline Microtime deadline after which we proceed anyway.
     * @return float 0.0 if claimed (or lock unavailable), else positive seconds until oldest slot expires.
     */
    private static function try_claim_slot($path, $limit, $window, $deadline) {
        $fh = SEOProStack_Db_Lock_Io::open_locked($path);
        if (null === $fh) {
            return 0.0;
        }
        $now   = microtime(true);
        $times = self::read_window($fh, $now, $window);
        if (count($times) < $limit || $now >= $deadline) {
            $times[] = $now;
            self::write_window($fh, self::trim_window($times, $limit));
            SEOProStack_Db_Lock_Io::close_locked($fh);
            return 0.0;
        }
        $wait = ($times[0] + $window) - $now;
        SEOProStack_Db_Lock_Io::close_locked($fh);
        return max(0.01, $wait);
    }

    /**
     * Bound timestamp list length during extreme bursts.
     *
     * @param float[] $times Timestamps.
     * @param int     $limit Limit.
     * @return float[]
     */
    private static function trim_window(array $times, $limit) {
        return count($times) > $limit * 4 ? array_slice($times, -$limit * 2) : $times;
    }

    /**
     * Read active timestamps within the sliding window from a locked handle.
     *
     * @param resource $fh     Locked file handle.
     * @param float    $now    Current microtime(true).
     * @param float    $window Window length in seconds.
     * @return float[] Sorted active timestamps.
     */
    private static function read_window($fh, $now, $window) {
        $raw = trim(SEOProStack_Db_Lock_Io::read_all($fh));
        if ('' === $raw) {
            return array();
        }
        $cutoff = $now - $window;
        $max_ts = $now + 5.0;
        $times  = array();
        foreach (explode("\n", $raw) as $line) {
            $ts = (float) $line;
            if ($ts > $cutoff && $ts <= $max_ts) {
                $times[] = $ts;
            }
        }
        sort($times, SORT_NUMERIC);
        return $times;
    }

    /**
     * Write timestamps back to a locked handle.
     *
     * @param resource $fh    Locked file handle.
     * @param float[]  $times Active timestamps.
     */
    private static function write_window($fh, array $times) {
        $lines = array();
        foreach ($times as $ts) {
            $lines[] = sprintf('%.6f', $ts);
        }
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, implode("\n", $lines) . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- per-UID sliding window file under flock.
        fflush($fh);
    }
}
