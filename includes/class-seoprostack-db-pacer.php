<?php
/**
 * Per-UID sliding-window database connection pacer and lightweight rare-event
 * statistics for SEO Pro Stack's Database connections feature.
 *
 * Pure PHP (no WordPress plugin API dependencies) so it can run inside
 * wp-content/db.php during require_wp_db(), before WordPress loads plugins or
 * connects to the database, and also be read by the admin UI, Site Health and
 * WP-CLI.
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

final class SEOProStack_Db_Pacer {

    /** Sliding window length in seconds (slightly over 1 s for clock jitter). */
    const DEFAULT_WINDOW = 1.05;

    /** Default maximum wait for web requests, in seconds. */
    const DEFAULT_WEB_MAX_WAIT = 6.0;

    /** Default maximum wait for CLI / cron processes, in seconds. */
    const DEFAULT_CLI_MAX_WAIT = 12.0;

    /** File prefix for the per-UID timestamp ring in the system temp directory. */
    const PACE_PREFIX = 'seoprostack-db-pace-';

    /** File prefix for the per-UID rare-event counters in the system temp directory. */
    const STATS_PREFIX = 'seoprostack-db-stats-';

    /**
     * Wait for a slot in the per-UID sliding window and record this new
     * connection attempt. Fails open (returns 0.0) if pacing is disabled or
     * the system temp folder cannot be used. Never holds flock() while
     * sleeping.
     *
     * @param int   $limit    Maximum new connections per window (<= 0 disables).
     * @param float $window   Sliding window length in seconds.
     * @param float $max_wait Maximum time to wait before proceeding anyway, in seconds.
     * @return float Total milliseconds spent waiting (0.0 when no wait was needed).
     */
    public static function acquire($limit, $window = self::DEFAULT_WINDOW, $max_wait = self::DEFAULT_WEB_MAX_WAIT) {
        $limit = (int) $limit;
        if ($limit <= 0) {
            return 0.0;
        }
        $window   = max(0.1, (float) $window);
        $max_wait = max(0.0, (float) $max_wait);
        $path     = self::pace_path();
        if ('' === $path) {
            return 0.0;
        }

        $started  = microtime(true);
        $deadline = $started + $max_wait;

        while (true) {
            $fh = self::open_locked($path);
            if (null === $fh) {
                return 0.0;
            }

            $now    = microtime(true);
            $times  = self::read_window($fh, $now, $window);
            $exceed = count($times) >= $limit;

            if (!$exceed || $now >= $deadline) {
                $times[] = $now;
                if (count($times) > $limit * 4) {
                    $times = array_slice($times, -$limit * 2);
                }
                self::write_window($fh, $times);
                self::close_locked($fh);
                $waited = (microtime(true) - $started) * 1000.0;
                return $waited >= 1.0 ? round($waited, 2) : 0.0;
            }

            $oldest = $times[0];
            $wait   = ($oldest + $window) - $now;
            self::close_locked($fh);

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                continue;
            }
            $sleep_s  = min(max($wait, 0.01), $remaining);
            $sleep_us = (int) ($sleep_s * 1000000.0) + self::jitter_us(5000, 25000);
            usleep(max(1000, $sleep_us));
        }
    }

    /**
     * Record a new connection that was opened without pre-acquiring a slot
     * (for example, when a warm worker held a cached persistent link for a
     * different database user and opened a fresh connection for this one).
     *
     * @param int   $limit  Configured per-window limit (<= 0 disables).
     * @param float $window Sliding window length in seconds.
     */
    public static function record($limit, $window = self::DEFAULT_WINDOW) {
        $limit = (int) $limit;
        if ($limit <= 0) {
            return;
        }
        $window = max(0.1, (float) $window);
        $path   = self::pace_path();
        if ('' === $path) {
            return;
        }
        $fh = self::open_locked($path);
        if (null === $fh) {
            return;
        }
        $now     = microtime(true);
        $times   = self::read_window($fh, $now, $window);
        $times[] = $now;
        if (count($times) > $limit * 4) {
            $times = array_slice($times, -$limit * 2);
        }
        self::write_window($fh, $times);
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
        if ('' === $path || !is_file($path)) {
            return 0;
        }
        $fh = self::open_locked($path);
        if (null === $fh) {
            return 0;
        }
        $count = count(self::read_window($fh, microtime(true), max(0.1, (float) $window)));
        self::close_locked($fh);
        return $count;
    }

    /**
     * Record a rare protective event (pacing wait, transient retry, fallback
     * or exhaustion). Never called on normal unpaced/reused requests.
     *
     * @param float $paced_ms  Milliseconds waited in the pacer (0 if not waited).
     * @param int   $retries   Number of transient retries performed.
     * @param bool  $fallback  Whether a persistent connect fell back to non-persistent.
     * @param bool  $failed    Whether all connection attempts failed.
     * @param int   $last_err  Last mysqli connect errno, if any.
     */
    public static function note_event($paced_ms, $retries, $fallback, $failed, $last_err = 0) {
        if ($paced_ms <= 0.0 && $retries <= 0 && !$fallback && !$failed) {
            return;
        }
        $path = self::stats_path();
        if ('' === $path) {
            return;
        }
        $fh = self::open_locked($path);
        if (null === $fh) {
            return;
        }
        $stats = self::decode_stats(self::read_all($fh));
        $now   = time();
        if (0 === $stats['since']) {
            $stats['since'] = $now;
        }
        if ($paced_ms > 0.0) {
            $stats['paced']++;
            $stats['max_pace_ms'] = max($stats['max_pace_ms'], (int) round($paced_ms));
            $stats['last_paced']  = $now;
        }
        if ($retries > 0) {
            $stats['retried']++;
            $stats['retry_attempts'] += (int) $retries;
            $stats['last_retried']    = $now;
            if ($last_err > 0) {
                $stats['last_errno'] = (int) $last_err;
            }
        }
        if ($fallback) {
            $stats['fallbacks']++;
        }
        if ($failed) {
            $stats['failed']++;
            $stats['last_failed'] = $now;
            if ($last_err > 0) {
                $stats['last_errno'] = (int) $last_err;
            }
        }
        $encoded = json_encode($stats); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs before wp-includes/functions.php or wp_json_encode() may be needed; pure ASCII ints.
        if (is_string($encoded)) {
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, $encoded); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- per-UID temp stats file under flock.
            fflush($fh);
        }
        self::close_locked($fh);
    }

    /**
     * Read the per-UID protective event statistics.
     *
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    public static function read_stats() {
        $path = self::stats_path();
        if ('' === $path || !is_file($path)) {
            return self::empty_stats();
        }
        $fh = self::open_locked($path);
        if (null === $fh) {
            return self::empty_stats();
        }
        $raw = self::read_all($fh);
        self::close_locked($fh);
        return self::decode_stats($raw);
    }

    /**
     * Reset the per-UID statistics file.
     *
     * @return bool
     */
    public static function reset_stats() {
        $path = self::stats_path();
        if ('' === $path || !is_file($path)) {
            return true;
        }
        $fh = self::open_locked($path);
        if (null === $fh) {
            return false;
        }
        $encoded = json_encode(self::empty_stats()); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure ASCII ints.
        if (is_string($encoded)) {
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, $encoded); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- per-UID temp stats file under flock.
            fflush($fh);
        }
        self::close_locked($fh);
        return true;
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
        return self::temp_file(self::STATS_PREFIX . self::uid() . '.json');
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
    private static function temp_file($name) {
        $dir = rtrim(sys_get_temp_dir(), '/\\');
        if ('' === $dir || !self::may_use($dir)) {
            return '';
        }
        $path = $dir . '/' . $name;
        if (file_exists($path)) {
            if (is_link($path) || !is_writable($path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- per-UID temp lock file, as fopen() below.
                return '';
            }
        } elseif (!is_writable($dir)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- per-UID temp lock directory.
            return '';
        }
        return $path;
    }

    /**
     * Open a per-UID temp file with an exclusive flock. Sets mode 0600 on
     * freshly created files so other accounts on non-CageFS hosts cannot read
     * or tamper with them.
     *
     * @param string $path File path.
     * @return resource|null
     */
    private static function open_locked($path) {
        $existed = file_exists($path);
        $fh      = @fopen($path, 'c+'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- per-UID temp coordination file; fails open if temp dir is full or restricted.
        if (!is_resource($fh)) {
            return null;
        }
        if (!$existed) {
            @chmod($path, 0600); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.PHP.NoSilencedErrors.Discouraged -- private per-UID temp file.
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
    private static function close_locked($fh) {
        flock($fh, LOCK_UN);
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- paired with fopen() in open_locked().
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
        $max_ts = $now + 5.0; // Ignore corrupted future timestamps.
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
     * Read entire contents of a locked handle from byte 0.
     *
     * @param resource $fh Locked handle.
     * @return string
     */
    private static function read_all($fh) {
        rewind($fh);
        $data = stream_get_contents($fh);
        return is_string($data) ? $data : '';
    }

    /**
     * Empty stats structure.
     *
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    private static function empty_stats() {
        return array(
            'since'          => 0,
            'paced'          => 0,
            'max_pace_ms'    => 0,
            'last_paced'     => 0,
            'retried'        => 0,
            'retry_attempts' => 0,
            'last_retried'   => 0,
            'fallbacks'      => 0,
            'failed'         => 0,
            'last_failed'    => 0,
            'last_errno'     => 0,
        );
    }

    /**
     * Decode stats JSON into a well-typed array.
     *
     * @param string $raw Raw JSON text.
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    private static function decode_stats($raw) {
        $defaults = self::empty_stats();
        if ('' === trim($raw)) {
            return $defaults;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }
        foreach ($defaults as $key => $value) {
            if (isset($decoded[$key]) && is_numeric($decoded[$key])) {
                $defaults[$key] = (int) $decoded[$key];
            }
        }
        return $defaults;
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
