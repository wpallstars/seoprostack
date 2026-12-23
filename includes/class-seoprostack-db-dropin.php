<?php
/**
 * Managed wp-content/db.php drop-in for SEO Pro Stack's Database connections
 * feature.
 *
 * Writes a tiny fail-open stub to wp-content/db.php atomically (same-folder
 * temp file + rename + OPcache invalidation) only when no third-party drop-in
 * or symlink is present, and removes only SEO Pro Stack's own marked file on
 * switch-off, plugin deactivation or uninstall.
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

final class SEOProStack_Db_Dropin {

    /** Drop-in filename inside WP_CONTENT_DIR. */
    const FILE = 'db.php';

    /** Marker identifying wp-content/db.php as managed by SEO Pro Stack. */
    const MARKER = 'SEO Pro Stack database connections';

    /** Current drop-in stub version. */
    const VERSION = 1;

    /**
     * Full path to wp-content/db.php.
     *
     * @return string
     */
    public static function path() {
        return defined('WP_CONTENT_DIR') ? untrailingslashit(WP_CONTENT_DIR) . '/' . self::FILE : '';
    }

    /**
     * Inspect the current state of wp-content/db.php without modifying disk.
     *
     * @param array|null $expected_config Optional target config to detect drift.
     * @return array{state:string,path:string,target:string,writable:bool,note:string}
     */
    public static function inspect($expected_config = null) {
        $path = self::path();
        if ('' === $path) {
            return array('state' => 'unwritable', 'path' => '', 'target' => '', 'writable' => false, 'note' => 'WP_CONTENT_DIR is not defined.');
        }
        $dir      = dirname($path);
        $writable = is_dir($dir) && wp_is_writable($dir);

        if (is_link($path)) {
            $target = readlink($path);
            $broken = !file_exists($path);
            return array(
                'state'    => $broken ? 'broken_symlink' : 'symlink',
                'path'     => $path,
                'target'   => is_string($target) ? $target : '',
                'writable' => $writable,
                'note'     => $broken ? 'A broken symlink exists at wp-content/db.php and was left untouched.' : 'A symlinked third-party wp-content/db.php is present and was left untouched.',
            );
        }

        if (!file_exists($path)) {
            return array(
                'state'    => $writable ? 'missing' : 'unwritable',
                'path'     => $path,
                'target'   => '',
                'writable' => $writable,
                'note'     => $writable ? '' : 'wp-content is not writable.',
            );
        }

        if (!is_file($path)) {
            return array(
                'state'    => 'foreign',
                'path'     => $path,
                'target'   => '',
                'writable' => $writable,
                'note'     => 'wp-content/db.php is not a regular file and was left untouched.',
            );
        }

        $contents = self::read_file($path);
        if (false === strpos($contents, self::MARKER)) {
            return array(
                'state'    => 'foreign',
                'path'     => $path,
                'target'   => '',
                'writable' => $writable,
                'note'     => 'Another plugin or host manages wp-content/db.php; SEO Pro Stack stands aside.',
            );
        }

        if (is_array($expected_config) && defined('SEOPROSTACK_DIR')) {
            $wanted = self::code($expected_config);
            if ($contents !== $wanted) {
                return array(
                    'state'    => 'outdated',
                    'path'     => $path,
                    'target'   => '',
                    'writable' => $writable,
                    'note'     => 'wp-content/db.php needs syncing to match current settings.',
                );
            }
        }

        return array(
            'state'    => 'active',
            'path'     => $path,
            'target'   => '',
            'writable' => $writable,
            'note'     => '',
        );
    }

    /**
     * Whether a path is a regular file owned by SEO Pro Stack.
     *
     * @param string $path Path to inspect.
     * @return bool
     */
    public static function is_ours($path) {
        if ('' === $path || is_link($path) || !is_file($path)) {
            return false;
        }
        return false !== strpos(self::read_file($path), self::MARKER);
    }

    /**
     * Install, update or remove wp-content/db.php to match $enabled and $config.
     * Never overwrites or removes foreign files or symlinks.
     *
     * @param bool  $enabled Whether the drop-in should be present.
     * @param array $config  Drop-in configuration (persistent, rate, retries).
     * @return array{ok:bool,action:string,state:string,note:string}
     */
    public static function sync($enabled, array $config = array()) {
        $info = self::inspect($enabled ? $config : null);
        $path = $info['path'];

        if (in_array($info['state'], array('foreign', 'symlink', 'broken_symlink'), true)) {
            return array('ok' => false, 'action' => 'skipped', 'state' => $info['state'], 'note' => $info['note']);
        }

        if (!$enabled) {
            if ('active' === $info['state'] || 'outdated' === $info['state']) {
                $removed = self::delete_ours($path);
                return array(
                    'ok'     => $removed,
                    'action' => $removed ? 'removed' : 'failed',
                    'state'  => $removed ? 'missing' : $info['state'],
                    'note'   => $removed ? '' : 'Could not remove wp-content/db.php.',
                );
            }
            return array('ok' => true, 'action' => 'noop', 'state' => 'missing', 'note' => '');
        }

        if (!defined('SEOPROSTACK_DIR')) {
            return array('ok' => false, 'action' => 'skipped', 'state' => $info['state'], 'note' => 'SEOPROSTACK_DIR is not defined.');
        }

        if ('active' === $info['state']) {
            return array('ok' => true, 'action' => 'noop', 'state' => 'active', 'note' => '');
        }

        if (!$info['writable']) {
            return array('ok' => false, 'action' => 'failed', 'state' => 'unwritable', 'note' => 'wp-content is not writable.');
        }

        $written = self::write_atomic($path, self::code($config));
        return array(
            'ok'     => $written,
            'action' => $written ? ('outdated' === $info['state'] ? 'updated' : 'installed') : 'failed',
            'state'  => $written ? 'active' : $info['state'],
            'note'   => $written ? '' : 'Could not write wp-content/db.php.',
        );
    }

    /**
     * Safely remove wp-content/db.php if and only if it is ours. Safe to call
     * during deactivation or uninstall without the full plugin loaded.
     *
     * @return bool True when removed or not ours/absent, false if deletion failed.
     */
    public static function remove() {
        $path = self::path();
        if (!self::is_ours($path)) {
            return true;
        }
        return self::delete_ours($path);
    }

    /**
     * Generate the drop-in PHP source with baked settings.
     *
     * @param array $config Configuration array (persistent, rate, retries).
     * @return string
     */
    public static function code(array $config = array()) {
        $persistent = isset($config['persistent']) ? (bool) $config['persistent'] : true;
        $rate       = isset($config['rate']) && is_numeric($config['rate']) ? max(0, (int) $config['rate']) : 15;
        $retries    = isset($config['retries']) && is_numeric($config['retries']) ? max(0, min(10, (int) $config['retries'])) : 4;

        $wpdb_expr = self::wpdb_path_expression();

        // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- generates static PHP literal expressions for the drop-in stub.
        return "<?php\n"
            . "/**\n"
            . " * Plugin Name: SEO Pro Stack Database Connections\n"
            . " * Description: Added by SEO Pro Stack for its \"Database connections\" setting. Removed when switched off or SEO Pro Stack is deactivated.\n"
            . " *\n"
            . ' * ' . self::MARKER . ' ' . self::VERSION . "\n"
            . " */\n\n"
            . "if (!defined('ABSPATH')) {\n"
            . "    exit;\n"
            . "}\n\n"
            . "(static function () {\n"
            . '    $sps_file = ' . $wpdb_expr . ";\n"
            . "    if (!is_file(\$sps_file) || !class_exists('wpdb', false) || isset(\$GLOBALS['wpdb'])) {\n"
            . "        return;\n"
            . "    }\n"
            . "    require_once \$sps_file;\n"
            . "    if (!class_exists('SEOProStack_WPDB', false)) {\n"
            . "        return;\n"
            . "    }\n"
            . "    \$GLOBALS['wpdb'] = new SEOProStack_WPDB(\n"
            . "        defined('DB_USER') ? DB_USER : '',\n"
            . "        defined('DB_PASSWORD') ? DB_PASSWORD : '',\n"
            . "        defined('DB_NAME') ? DB_NAME : '',\n"
            . "        defined('DB_HOST') ? DB_HOST : '',\n"
            . "        array(\n"
            . '            \'version\'    => ' . self::VERSION . ",\n"
            . '            \'persistent\' => ' . var_export($persistent, true) . ",\n"
            . '            \'rate\'       => ' . $rate . ",\n"
            . '            \'retries\'    => ' . $retries . ",\n"
            . "        )\n"
            . "    );\n"
            . "})();\n";
        // phpcs:enable
    }

    /**
     * PHP expression locating includes/class-seoprostack-wpdb.php at
     * require_wp_db() time (before WP_PLUGIN_DIR is defined). Uses a
     * WP_CONTENT_DIR-relative path when the plugin lives under wp-content so
     * site clones remain portable, falling back to an absolute literal.
     *
     * @return string
     */
    private static function wpdb_path_expression() {
        $target  = wp_normalize_path(SEOPROSTACK_DIR . 'includes/class-seoprostack-wpdb.php');
        $content = defined('WP_CONTENT_DIR') ? untrailingslashit(wp_normalize_path(WP_CONTENT_DIR)) : '';

        // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- generates a static PHP path literal.
        if ('' !== $content && 0 === strpos($target, $content . '/')) {
            $rel = substr($target, strlen($content));
            return 'WP_CONTENT_DIR . ' . var_export($rel, true);
        }
        return var_export($target, true);
        // phpcs:enable
    }

    /**
     * Atomically write a drop-in file via a same-directory temp file + rename
     * so concurrent web requests never read a partial PHP file.
     *
     * @param string $path    Target path.
     * @param string $content Complete file contents.
     * @return bool
     */
    private static function write_atomic($path, $content) {
        $dir = dirname($path);
        $tmp = $dir . '/.seoprostack-db-' . str_replace('.', '', uniqid('', true)) . '.tmp';

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- atomic temp write before rename(); caller handles failure cleanly.
        $written = @file_put_contents($tmp, $content, LOCK_EX);
        if (false === $written || strlen($content) !== $written) {
            if (file_exists($tmp)) {
                wp_delete_file($tmp);
            }
            return false;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.PHP.NoSilencedErrors.Discouraged -- match standard PHP drop-in permissions.
        @chmod($tmp, 0644);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- atomic POSIX replacement of wp-content/db.php.
        if (!@rename($tmp, $path)) {
            wp_delete_file($tmp);
            return false;
        }

        self::invalidate_opcache($path);
        return true;
    }

    /**
     * Delete our drop-in and invalidate OPcache.
     *
     * @param string $path Drop-in path.
     * @return bool
     */
    private static function delete_ours($path) {
        if (!self::is_ours($path)) {
            return true;
        }
        wp_delete_file($path);
        self::invalidate_opcache($path);
        return !file_exists($path);
    }

    /**
     * Read a local drop-in file.
     *
     * @param string $path File path.
     * @return string
     */
    private static function read_file($path) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- local drop-in file read.
        $raw = @file_get_contents($path);
        return is_string($raw) ? $raw : '';
    }

    /**
     * Invalidate OPcache for a drop-in path when OPcache is enabled.
     *
     * @param string $path File path.
     */
    private static function invalidate_opcache($path) {
        if (function_exists('opcache_invalidate')) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- OPcache may restrict invalidation via opcache.restrict_api.
            @opcache_invalidate($path, true);
        }
    }
}
