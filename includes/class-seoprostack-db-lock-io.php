<?php
/**
 * Low-level per-UID temporary file and flock I/O helpers for SEO Pro Stack's
 * Database connections feature (pure PHP, zero WordPress plugin API dependencies).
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

final class SEOProStack_Db_Lock_Io {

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
     * Invoke a callable with PHP warnings temporarily suppressed without '@'.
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
