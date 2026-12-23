<?php
/**
 * Pure-PHP host parsing, config bounds and mysqli inspection helpers for
 * SEOProStack_WPDB (loaded at require_wp_db() time).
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

final class SEOProStack_Db_Host {

    /**
     * Parse DB_HOST cleanly even if a leading 'p:' persistent prefix was set.
     *
     * @param wpdb   $wpdb     Database object providing parse_db_host().
     * @param string $raw_host Raw DB_HOST value.
     * @return array{0:string,1:int|null,2:string|null,3:bool}
     */
    public static function resolve($wpdb, $raw_host) {
        $explicit  = 0 === strpos($raw_host, 'p:');
        $clean     = $explicit ? substr($raw_host, 2) : $raw_host;
        $host_data = $wpdb->parse_db_host($clean);
        if (!is_array($host_data)) {
            return array($clean, null, null, $explicit);
        }
        $host   = (string) $host_data[0];
        $port   = null === $host_data[1] ? null : (int) $host_data[1];
        $socket = null === $host_data[2] ? null : (string) $host_data[2];
        if ((bool) $host_data[3] && extension_loaded('mysqlnd')) {
            $host = '[' . $host . ']';
        }
        return array($host, $port, $socket, $explicit);
    }

    /**
     * Format the mysqli host argument with optional 'p:' persistent prefix.
     *
     * @param string $host       Parsed host name or IP.
     * @param bool   $persistent Whether to request a persistent link.
     * @return string
     */
    public static function format($host, $persistent) {
        if (!$persistent) {
            return $host;
        }
        $base = '' !== $host ? $host : 'localhost';
        return 'p:' . $base;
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

    /** @return int Cached persistent mysqli links in this PHP worker. */
    public static function cached_plinks() {
        if (!function_exists('mysqli_get_links_stats')) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_links_stats -- checks worker cached persistent links.
        $stats = mysqli_get_links_stats();
        return isset($stats['cached_plinks']) ? (int) $stats['cached_plinks'] : 0;
    }

    /**
     * Build the full connection context (parsed host, flags, persistent mode,
     * sliding-window pacing bounds and total attempt count).
     *
     * @param wpdb   $wpdb               Database object.
     * @param string $raw_host           Raw DB_HOST string.
     * @param bool   $persistent_enabled Whether config allows persistent links.
     * @param int    $max_retries        Maximum transient retries.
     * @return array{host:string,port:int|null,socket:string|null,flags:int,persistent:bool,window:float,max_wait:float,attempts:int}
     */
    public static function context($wpdb, $raw_host, $persistent_enabled, $max_retries) {
        list($host, $port, $socket, $explicit) = self::resolve($wpdb, $raw_host);
        $is_cli       = in_array(PHP_SAPI, array('cli', 'phpdbg'), true);
        $default_wait = $is_cli ? SEOProStack_Db_Pacer::DEFAULT_CLI_MAX_WAIT : SEOProStack_Db_Pacer::DEFAULT_WEB_MAX_WAIT;
        $persistent   = !$is_cli && self::ini_bool('mysqli.allow_persistent') && (!defined('SEOPROSTACK_DB_PERSISTENT') || (bool) constant('SEOPROSTACK_DB_PERSISTENT')) && ($persistent_enabled || $explicit);

        return array(
            'host'       => $host,
            'port'       => $port,
            'socket'     => $socket,
            'flags'      => defined('MYSQL_CLIENT_FLAGS') ? (int) constant('MYSQL_CLIENT_FLAGS') : 0,
            'persistent' => $persistent,
            'window'     => self::float_const('SEOPROSTACK_DB_PACE_WINDOW', SEOProStack_Db_Pacer::DEFAULT_WINDOW, 0.1, 10.0),
            'max_wait'   => self::float_const('SEOPROSTACK_DB_PACE_MAX_WAIT', $default_wait, 0.5, 30.0),
            'attempts'   => $max_retries + 1,
        );
    }

    /**
     * Extract non-zero errno after a failed mysqli_real_connect().
     *
     * @param mysqli $dbh Handle.
     * @return int
     */
    public static function read_connect_errno($dbh) {
        $errno = (int) $dbh->connect_errno;
        if (0 === $errno && function_exists('mysqli_connect_errno')) {
            $errno = (int) mysqli_connect_errno(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_errno -- reads failed connect errno.
        }
        return $errno > 0 ? $errno : -1;
    }
}
