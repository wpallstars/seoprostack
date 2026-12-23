<?php
/**
 * Per-UID sliding-window database connection pacer for SEO Pro Stack's
 * Database connections feature.
 *
 * Pure PHP (no WordPress plugin API dependencies) so it can run inside
 * wp-content/db.php during require_wp_db(), before WordPress loads plugins or
 * connects to the database. Rare-event statistics live in SEOProStack_Db_Stats.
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

        while (true) {
            $wait = self::try_claim_slot($path, $limit, $window, $deadline);
            if ($wait <= 0.0) {
                $waited = (microtime(true) - $started) * 1000.0;
                return $waited >= 1.0 ? round($waited, 2) : 0.0;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining > 0.0) {
                $sleep_us = (int) (min(max($wait, 0.01), $remaining) * 1000000.0) + self::jitter_us(5000, 25000);
                usleep(max(1000, $sleep_us));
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
        $fh    = '' !== $path ? self::open_locked($path) : null;
        if (null === $fh) {
            return;
        }
        $now     = microtime(true);
        $times   = self::read_window($fh, $now, max(0.1, (float) $window));
        $times[] = $now;
        self::write_window($fh, self::trim_window($times, $limit));
        self::close_locked($fh);
    }

    /**
     * Count new connections currently recorded inside the active sliding window.
     *
     * @param float $window Sliding window length in seconds.
     * @return int
     */
    public static function active_count($window = self::DEFAULT_WINDOW) {
        $path = self::pace_path();
        $fh   = '' !== $path && is_file($path) ? self::open_locked($path) : null;
        if (null === $fh) {
            return 0;
        }
        $count = count(self::read_window($fh, microtime(true), max(0.1, (float) $window)));
        self::close_locked($fh);
        return $count;
    }

    /**
     * Delegate rare-event recording to SEOProStack_Db_Stats.
     *
     * @param float $paced_ms Milliseconds waited in the pacer.
     * @param int   $retries  Retries executed.
     * @param bool  $fallback Fell back from persistent.
     * @param bool  $failed   All attempts failed.
     * @param int   $last_err Last mysqli errno.
     */
    public static function note_event($paced_ms, $retries, $fallback, $failed, $last_err = 0) {
        SEOProStack_Db_Stats::note_event($paced_ms, $retries, $fallback, $failed, $last_err);
    }

    /**
     * Read per-UID protective event statistics.
     *
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    public static function read_stats() {
        return SEOProStack_Db_Stats::read();
    }

    /**
     * Reset per-UID statistics.
     *
     * @return bool
     */
    public static function reset_stats() {
        return SEOProStack_Db_Stats::reset();
    }

    /**
     * Path of the per-UID pacing file, or '' if unavailable.
     *
     * @return string
     */
    public static function pace_path() {
        return self::temp_file(self::PACE_PREFIX . self::uid() . '.dat');
    }

    /**
     * Path of the per-UID stats file, or '' if unavailable.
     *
     * @return string
     */
    public static function stats_path() {
        return SEOProStack_Db_Stats::stats_path();
    }

    /**
     * Effective system user ID.
     *
     * @return int
     */
    public static function uid() {
        if (function_exists('posix_geteuid')) {
            return (int) posix_geteuid();
        }
        $uid = getmyuid();
        return false === $uid ? 0 : (int) $uid;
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
     * Resolve a file path in the system temp directory if open_basedir and
     * permissions allow it.
     *
     * @param string $name File basename.
     * @return string
     */
    public static function temp_file($name) {
        $dir = rtrim(sys_get_temp_dir(), '/\\');
        if ('' === $dir || !self::may_use($dir)) {
            return '';
        }
        $path = $dir . '/' . $name;
        if (file_exists($path)) {
            $ok = !is_link($path) && is_writable($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- per-UID temp lock file.
            return $ok ? $path : '';
        }
        return is_writable($dir) ? $path : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- per-UID temp lock directory.
    }

    /**
     * Open a per-UID temp file with an exclusive flock (mode 0600 on creation).
     *
     * @param string $path File path.
     * @return resource|null
     */
    public static function open_locked($path) {
        $existed = file_exists($path);
        $fh      = self::quiet_call(function () use ($path) {
            return fopen($path, 'c+'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- per-UID temp coordination file.
        });
        if (!is_resource($fh)) {
            return null;
        }
        if (!$existed) {
            self::quiet_call(function () use ($path) {
                return chmod($path, 0600); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- private per-UID temp file.
            });
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- cleanup after failed flock.
            return null;
        }
        return $fh;
    }

    /**
     * Unlock and close a locked file handle.
     *
     * @param resource $fh Handle.
     */
    public static function close_locked($fh) {
        flock($fh, LOCK_UN);
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- paired with fopen() in open_locked().
    }

    /**
     * Read entire contents of a locked handle from byte 0.
     *
     * @param resource $fh Locked handle.
     * @return string
     */
    public static function read_all($fh) {
        rewind($fh);
        $data = stream_get_contents($fh);
        return is_string($data) ? $data : '';
    }

    /**
     * Invoke a callable with PHP warnings temporarily suppressed without using '@'.
     *
     * @param callable $fn Callback to execute.
     * @return mixed
     */
    public static function quiet_call($fn) {
        set_error_handler(static function () { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped warning suppression for fail-open temp/connect I/O.
            return true;
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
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
        $fh = self::open_locked($path);
        if (null === $fh) {
            return 0.0;
        }
        $now   = microtime(true);
        $times = self::read_window($fh, $now, $window);
        if (count($times) < $limit || $now >= $deadline) {
            $times[] = $now;
            self::write_window($fh, self::trim_window($times, $limit));
            self::close_locked($fh);
            return 0.0;
        }
        $wait = ($times[0] + $window) - $now;
        self::close_locked($fh);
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
        $raw = trim(self::read_all($fh));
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

    /**
     * Whether PHP's open_basedir allows accessing this directory without warning.
     *
     * @param string $dir Directory without trailing slash.
     * @return bool
     */
    private static function may_use($dir) {
        $allowed = (string) ini_get('open_basedir');
        if ('' === $allowed) {
            return true;
        }
        foreach (explode(PATH_SEPARATOR, $allowed) as $path) {
            $path = rtrim($path, '/\\');
            if ('' !== $path && 0 === strpos($dir . '/', $path . '/')) {
                return true;
            }
        }
        return false;
    }
}
