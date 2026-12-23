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
            return self::result('unwritable', '', '', false, 'WP_CONTENT_DIR is not defined.');
        }
        $writable = is_dir(dirname($path)) && wp_is_writable(dirname($path));
        if (is_link($path)) {
            return self::inspect_symlink($path, $writable);
        }
        if (!file_exists($path)) {
            return self::result($writable ? 'missing' : 'unwritable', $path, '', $writable, $writable ? '' : 'wp-content is not writable.');
        }
        return self::inspect_file($path, $writable, $expected_config);
    }

    /**
     * Whether a path is a regular file owned by SEO Pro Stack.
     *
     * @param string $path Path to inspect.
     * @return bool
     */
    public static function is_ours($path) {
        return '' !== $path && !is_link($path) && is_file($path) && false !== strpos(self::read_file($path), self::MARKER);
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
        if (in_array($info['state'], array('foreign', 'symlink', 'broken_symlink'), true)) {
            return self::sync_outcome(false, 'skipped', $info['state'], $info['note']);
        }
        return $enabled ? self::sync_enable($info, $config) : self::sync_disable($info);
    }

    /**
     * Safely remove wp-content/db.php if and only if it is ours. Safe to call
     * during deactivation or uninstall without the full plugin loaded.
     *
     * @return bool
     */
    public static function remove() {
        $path = self::path();
        if (!self::is_ours($path)) {
            return true;
        }
        wp_delete_file($path);
        self::invalidate_opcache($path);
        return !file_exists($path);
    }

    /**
     * Generate the drop-in PHP source with baked settings.
     *
     * @param array $config Configuration array (persistent, rate, retries).
     * @return string
     */
    public static function code(array $config = array()) {
        $persistent = !isset($config['persistent']) || (bool) $config['persistent'];
        $rate       = isset($config['rate']) && is_numeric($config['rate']) ? max(0, (int) $config['rate']) : 15;
        $retries    = isset($config['retries']) && is_numeric($config['retries']) ? max(0, min(10, (int) $config['retries'])) : 4;
        $wpdb_expr  = self::wpdb_path_expression();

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
     * Build a uniform inspection result.
     *
     * @param string $state    State key.
     * @param string $path     Path.
     * @param string $target   Symlink target.
     * @param bool   $writable Writable flag.
     * @param string $note     Note text.
     * @return array{state:string,path:string,target:string,writable:bool,note:string}
     */
    private static function result($state, $path, $target, $writable, $note) {
        return array('state' => $state, 'path' => $path, 'target' => $target, 'writable' => $writable, 'note' => $note);
    }

    /**
     * Build a uniform sync outcome.
     *
     * @param bool   $ok     Success flag.
     * @param string $action Action taken.
     * @param string $state  Resulting state.
     * @param string $note   Diagnostic note.
     * @return array{ok:bool,action:string,state:string,note:string}
     */
    private static function sync_outcome($ok, $action, $state, $note) {
        return array('ok' => $ok, 'action' => $action, 'state' => $state, 'note' => $note);
    }

    /**
     * Inspect a symlink at wp-content/db.php.
     *
     * @param string $path     Path.
     * @param bool   $writable Writable flag.
     * @return array{state:string,path:string,target:string,writable:bool,note:string}
     */
    private static function inspect_symlink($path, $writable) {
        $raw    = readlink($path);
        $target = is_string($raw) ? $raw : '';
        $broken = !file_exists($path);
        $note   = $broken
            ? 'A broken symlink exists at wp-content/db.php and was left untouched.'
            : 'A symlinked third-party wp-content/db.php is present and was left untouched.';
        return self::result($broken ? 'broken_symlink' : 'symlink', $path, $target, $writable, $note);
    }

    /**
     * Inspect an existing non-symlink entry at wp-content/db.php.
     *
     * @param string     $path            Path.
     * @param bool       $writable        Writable flag.
     * @param array|null $expected_config Expected config for drift check.
     * @return array{state:string,path:string,target:string,writable:bool,note:string}
     */
    private static function inspect_file($path, $writable, $expected_config) {
        if (!is_file($path)) {
            return self::result('foreign', $path, '', $writable, 'wp-content/db.php is not a regular file and was left untouched.');
        }
        $contents = self::read_file($path);
        if (false === strpos($contents, self::MARKER)) {
            return self::result('foreign', $path, '', $writable, 'Another plugin or host manages wp-content/db.php; SEO Pro Stack stands aside.');
        }
        if (is_array($expected_config) && defined('SEOPROSTACK_DIR') && $contents !== self::code($expected_config)) {
            return self::result('outdated', $path, '', $writable, 'wp-content/db.php needs syncing to match current settings.');
        }
        return self::result('active', $path, '', $writable, '');
    }

    /**
     * Remove our drop-in when the feature is switched off.
     *
     * @param array $info Result of inspect().
     * @return array{ok:bool,action:string,state:string,note:string}
     */
    private static function sync_disable(array $info) {
        if ('active' !== $info['state'] && 'outdated' !== $info['state']) {
            return self::sync_outcome(true, 'noop', 'missing', '');
        }
        $removed = self::remove();
        return self::sync_outcome($removed, $removed ? 'removed' : 'failed', $removed ? 'missing' : $info['state'], $removed ? '' : 'Could not remove wp-content/db.php.');
    }

    /**
     * Install or update our drop-in when the feature is switched on.
     *
     * @param array $info   Result of inspect().
     * @param array $config Drop-in config.
     * @return array{ok:bool,action:string,state:string,note:string}
     */
    private static function sync_enable(array $info, array $config) {
        if (!defined('SEOPROSTACK_DIR')) {
            return self::sync_outcome(false, 'skipped', $info['state'], 'SEOPROSTACK_DIR is not defined.');
        }
        if ('active' === $info['state']) {
            return self::sync_outcome(true, 'noop', 'active', '');
        }
        if (!$info['writable']) {
            return self::sync_outcome(false, 'failed', 'unwritable', 'wp-content is not writable.');
        }
        if (!self::write_atomic($info['path'], self::code($config))) {
            return self::sync_outcome(false, 'failed', $info['state'], 'Could not write wp-content/db.php.');
        }
        return self::sync_outcome(true, 'outdated' === $info['state'] ? 'updated' : 'installed', 'active', '');
    }

    /**
     * PHP expression locating includes/class-seoprostack-wpdb.php at
     * require_wp_db() time (before WP_PLUGIN_DIR is defined).
     *
     * @return string
     */
    private static function wpdb_path_expression() {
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
     * Atomically write a drop-in file via a same-directory temp file + rename.
     *
     * @param string $path    Target path.
     * @param string $content Complete file contents.
     * @return bool
     */
    private static function write_atomic($path, $content) {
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
    private static function read_file($path) {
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
    private static function invalidate_opcache($path) {
        if (function_exists('opcache_invalidate')) {
            self::quiet(function () use ($path) {
                return opcache_invalidate($path, true);
            });
        }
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
