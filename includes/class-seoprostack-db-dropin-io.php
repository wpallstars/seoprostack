<?php
/**
 * Atomic file I/O and OPcache invalidation helpers for SEO Pro Stack's
 * managed wp-content/db.php drop-in.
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

final class SEOProStack_Db_Dropin_Io {

    /**
     * Atomically write a drop-in file via a same-directory temp file + rename.
     *
     * @param string $path    Target path.
     * @param string $content Complete file contents.
     * @return bool
     */
    public static function write_atomic($path, $content) {
        $tmp     = dirname($path) . '/.seoprostack-db-' . str_replace('.', '', uniqid('', true)) . '.tmp';
        $written = self::quiet(function () use ($tmp, $content) {
            return file_put_contents($tmp, $content, LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- atomic temp write before rename().
        });
        if (strlen($content) !== $written) {
            wp_delete_file($tmp);
            return false;
        }
        self::quiet(function () use ($tmp) {
            return chmod($tmp, 0640); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- owner+group readable only (no world read).
        });
        $renamed = (bool) self::quiet(function () use ($tmp, $path) {
            return rename($tmp, $path); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic POSIX replacement of wp-content/db.php.
        });
        if (!$renamed) {
            wp_delete_file($tmp);
            return false;
        }
        self::invalidate_opcache($path);
        return true;
    }

    /**
     * Read a local drop-in file without emitting warnings.
     *
     * @param string $path File path.
     * @return string
     */
    public static function read_file($path) {
        $raw = self::quiet(function () use ($path) {
            return file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local drop-in file read.
        });
        return is_string($raw) ? $raw : '';
    }

    /**
     * Invalidate OPcache for a drop-in path when OPcache is enabled.
     *
     * @param string $path File path.
     */
    public static function invalidate_opcache($path) {
        if (function_exists('opcache_invalidate')) {
            self::quiet(function () use ($path) {
                return opcache_invalidate($path, true);
            });
        }
    }

    /**
     * PHP expression locating includes/class-seoprostack-wpdb.php at
     * require_wp_db() time (before WP_PLUGIN_DIR is defined).
     *
     * @return string
     */
    public static function wpdb_path_expression() {
        $target  = wp_normalize_path(SEOPROSTACK_DIR . 'includes/class-seoprostack-wpdb.php');
        $content = defined('WP_CONTENT_DIR') ? untrailingslashit(wp_normalize_path(WP_CONTENT_DIR)) : '';

        // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- generates a static PHP path literal.
        if ('' !== $content && 0 === strpos($target, $content . '/')) {
            return 'WP_CONTENT_DIR . ' . var_export(substr($target, strlen($content)), true);
        }
        return var_export($target, true);
        // phpcs:enable
    }

    /**
     * Invoke a callable with PHP warnings suppressed (works standalone in uninstall.php).
     *
     * @param callable $fn Callback.
     * @return mixed
     */
    private static function quiet($fn) {
        set_error_handler(static function () { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped warning suppression for drop-in I/O without '@'.
            return true;
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }
}
