<?php
/**
 * Rare-event per-UID database connection statistics for SEO Pro Stack's
 * Database connections feature.
 *
 * Written only when a connection actually waits in the pacer, retries a
 * transient refusal, falls back from persistent mode, or fails completely
 * (zero file I/O on normal web requests).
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

final class SEOProStack_Db_Stats {

    /** File prefix for the per-UID rare-event counters in the system temp directory. */
    const STATS_PREFIX = 'seoprostack-db-stats-';

    /**
     * Record a rare protective event (pacing wait, transient retry, fallback
     * or exhaustion). Never called on normal unpaced/reused requests.
     *
     * @param float $paced_ms Milliseconds waited in the pacer (0 if not waited).
     * @param int   $retries  Number of transient retries performed.
     * @param bool  $fallback Whether a persistent connect fell back to non-persistent.
     * @param bool  $failed   Whether all connection attempts failed.
     * @param int   $last_err Last mysqli connect errno, if any.
     */
    public static function note_event($paced_ms, $retries, $fallback, $failed, $last_err = 0) {
        if ($paced_ms <= 0.0 && $retries <= 0 && !$fallback && !$failed) {
            return;
        }
        $path = self::stats_path();
        if ('' === $path) {
            return;
        }
        $fh = SEOProStack_Db_Pacer::open_locked($path);
        if (null === $fh) {
            return;
        }
        $stats = self::decode(SEOProStack_Db_Pacer::read_all($fh));
        $stats = self::apply_event($stats, $paced_ms, $retries, $fallback, $failed, $last_err);
        self::write_locked($fh, $stats);
        SEOProStack_Db_Pacer::close_locked($fh);
    }

    /**
     * Read the per-UID protective event statistics.
     *
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    public static function read() {
        $path = self::stats_path();
        if ('' === $path || !is_file($path)) {
            return self::empty_stats();
        }
        $fh = SEOProStack_Db_Pacer::open_locked($path);
        if (null === $fh) {
            return self::empty_stats();
        }
        $raw = SEOProStack_Db_Pacer::read_all($fh);
        SEOProStack_Db_Pacer::close_locked($fh);
        return self::decode($raw);
    }

    /**
     * Reset the per-UID statistics file.
     *
     * @return bool
     */
    public static function reset() {
        $path = self::stats_path();
        if ('' === $path || !is_file($path)) {
            return true;
        }
        $fh = SEOProStack_Db_Pacer::open_locked($path);
        if (null === $fh) {
            return false;
        }
        self::write_locked($fh, self::empty_stats());
        SEOProStack_Db_Pacer::close_locked($fh);
        return true;
    }

    /**
     * Path of the per-UID stats file, or '' if unavailable.
     *
     * @return string
     */
    public static function stats_path() {
        return SEOProStack_Db_Pacer::temp_file(self::STATS_PREFIX . SEOProStack_Db_Pacer::uid() . '.json');
    }

    /**
     * Parse a boolean php.ini directive safely across PHP 7.4 - 8.5.
     *
     * @param string $key INI directive name.
     * @return bool
     */
    public static function ini_bool($key) {
        $val = ini_get($key);
        return false !== $val && in_array(strtolower(trim((string) $val)), array('1', 'on', 'true', 'yes'), true);
    }

    /**
     * Read a bounded integer from an associative config array.
     *
     * @param array  $arr     Config array.
     * @param string $key     Key name.
     * @param int    $default Fallback.
     * @param int    $min     Minimum.
     * @param int    $max     Maximum.
     * @return int
     */
    public static function int_val(array $arr, $key, $default, $min, $max) {
        $val = isset($arr[$key]) && is_numeric($arr[$key]) ? (int) $arr[$key] : $default;
        return max($min, min($max, $val));
    }

    /**
     * Read a bounded integer constant if defined.
     *
     * @param string $name    Constant name.
     * @param int    $default Fallback.
     * @param int    $min     Minimum.
     * @param int    $max     Maximum.
     * @return int
     */
    public static function int_const($name, $default, $min, $max) {
        $val = defined($name) && is_numeric(constant($name)) ? (int) constant($name) : $default;
        return max($min, min($max, $val));
    }

    /**
     * Read a bounded float constant if defined.
     *
     * @param string $name    Constant name.
     * @param float  $default Fallback.
     * @param float  $min     Minimum.
     * @param float  $max     Maximum.
     * @return float
     */
    public static function float_const($name, $default, $min, $max) {
        $val = defined($name) && is_numeric(constant($name)) ? (float) constant($name) : $default;
        return max($min, min($max, $val));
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
     * Fold one event into the stats array.
     *
     * @param array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int} $stats Existing stats.
     * @param float $paced_ms Milliseconds waited.
     * @param int   $retries  Retries executed.
     * @param bool  $fallback Fell back from persistent.
     * @param bool  $failed   All attempts failed.
     * @param int   $last_err Last mysqli errno.
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    private static function apply_event(array $stats, $paced_ms, $retries, $fallback, $failed, $last_err) {
        $now = time();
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
        }
        if ($fallback) {
            $stats['fallbacks']++;
        }
        if ($failed) {
            $stats['failed']++;
            $stats['last_failed'] = $now;
        }
        if ($last_err > 0 && ($retries > 0 || $failed)) {
            $stats['last_errno'] = (int) $last_err;
        }
        return $stats;
    }

    /**
     * Write JSON-encoded stats to a locked handle.
     *
     * @param resource $fh    Locked handle.
     * @param array    $stats Stats array.
     */
    private static function write_locked($fh, array $stats) {
        $encoded = json_encode($stats); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure ASCII ints; runs before WordPress plugins load.
        if (!is_string($encoded)) {
            return;
        }
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, $encoded); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- per-UID temp stats file under flock.
        fflush($fh);
    }

    /**
     * Decode stats JSON into a well-typed array.
     *
     * @param string $raw Raw JSON text.
     * @return array{since:int,paced:int,max_pace_ms:int,last_paced:int,retried:int,retry_attempts:int,last_retried:int,fallbacks:int,failed:int,last_failed:int,last_errno:int}
     */
    private static function decode($raw) {
        $defaults = self::empty_stats();
        $decoded  = '' !== trim($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return $defaults;
        }
        foreach (array_keys($defaults) as $key) {
            if (isset($decoded[$key]) && is_numeric($decoded[$key])) {
                $defaults[$key] = (int) $decoded[$key];
            }
        }
        return $defaults;
    }
}
