<?php
/**
 * Database connections: keep shared-hosting accounts under their per-second
 * new MySQL connection limit and recover cleanly from transient connection
 * refusals.
 *
 * Installs a managed, fail-open wp-content/db.php drop-in (SEOProStack_WPDB)
 * that:
 * - reuses mysqli persistent connections ('p:' prefix) in web PHP workers
 *   (never CLI/phpdbg), fixing wpdb::parse_db_host()'s colon split;
 * - paces brand-new connections across every WordPress install sharing the
 *   same Linux UID via a per-UID sliding window in the system temp folder;
 * - retries transient connection-refusal / limit errors (2002, 2006, 2013,
 *   1040, 1203, 1226) with jittered backoff and non-persistent fallback.
 *
 * Never overwrites or removes third-party wp-content/db.php drop-ins or
 * symlinks. On multisite, one wp-content/db.php serves the entire network and
 * is configured from the main site.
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

require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-db-pacer.php';
require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-db-dropin.php';

class SEOProStack_Db_Connections extends SEOProStack_Feature {

    /** Master switch setting key. */
    const KEY = 'db_connections';

    /** Child setting: persistent web connections ('p:'). */
    const PERSISTENT_KEY = 'db_connections_persistent';

    /** Child setting: per-UID new connections per second limit (0 = off). */
    const RATE_KEY = 'db_connections_rate';

    /** Site Health test ID. */
    const TEST = 'seoprostack-db-connections';

    /**
     * Settings schema.
     *
     * @return array
     */
    public static function settings() {
        return array(
            self::KEY => array(
                'type'        => 'bool',
                'default'     => true,
                'tab'         => is_multisite() && !is_main_site() ? '' : 'server',
                'network'     => false,
                'panel'       => true,
                'reload'      => true,
                'label'       => __('Database connections', 'seoprostack'),
                'description' => __('Keep shared-hosting accounts below per-second MySQL connection limits and prevent “Error establishing a database connection” errors during traffic bursts or concurrent cron jobs. Installs a managed wp-content/db.php drop-in that reuses persistent connections in web PHP workers, paces brand-new connections across all installs of the same system user, and retries transient connection refusals with jittered backoff. Leaves any existing third-party db.php untouched and removes itself when switched off or deactivated. On multisite, configured from the main site for the whole network.', 'seoprostack'),
            ),
            self::PERSISTENT_KEY => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'network'     => false,
                'reload'      => true,
                'label'       => __('Reuse connections between web requests', 'seoprostack'),
                'description' => __('Use mysqli persistent connections in web PHP workers (never WP-CLI), so warm workers serve uncached requests without opening new MySQL connections. Falls back automatically to non-persistent connections if the server hits a connection-count limit.', 'seoprostack'),
            ),
            self::RATE_KEY => array(
                'type'        => 'int',
                'default'     => 15,
                'min'         => 0,
                'max'         => 500,
                'unit'        => __('new connections / second', 'seoprostack'),
                'parent'      => self::KEY,
                'network'     => false,
                'reload'      => true,
                'label'       => __('Account connection pace limit', 'seoprostack'),
                'description' => __('Maximum brand-new MySQL connections per second shared across every WordPress install running under this system user (default 15, safely below common 20/s shared-host limits). Set to 0 to disable pacing. Override in wp-config.php with SEOPROSTACK_DB_CONN_LIMIT.', 'seoprostack'),
            ),
        );
    }

    /**
     * Register hooks. Runs even when switched off so turning the switch off
     * removes our drop-in cleanly.
     */
    public static function boot() {
        if (is_multisite() && !is_main_site()) {
            return;
        }

        add_action('seoprostack_settings_changed', array(__CLASS__, 'settings_changed'), 10, 2);
        add_filter('site_status_tests', array(__CLASS__, 'tests'));

        if (is_admin() && !wp_doing_ajax()) {
            add_action('admin_init', array(__CLASS__, 'maybe_sync'));
            add_action('seoprostack_setting_panel', array(__CLASS__, 'panel'));
        }

        // Sync automatically on WP-CLI or cron only when runtime state differs from desired state
        // (zero disk I/O on normal web requests or once the drop-in is already active).
        if ((defined('WP_CLI') && WP_CLI) || wp_doing_cron()) {
            if (self::needs_runtime_sync()) {
                self::sync();
            }
        }

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('seoprostack db-connections', array(__CLASS__, 'cli'));
        }
    }

    /**
     * Build the effective drop-in configuration array from settings + filter.
     *
     * @return array{persistent:bool,rate:int,retries:int}
     */
    public static function config() {
        $config = array(
            'persistent' => (bool) SEOProStack_Settings::get(self::PERSISTENT_KEY),
            'rate'       => max(0, (int) SEOProStack_Settings::get(self::RATE_KEY)),
            'retries'    => 4,
        );
        /**
         * Filter the Database connections drop-in configuration written to
         * wp-content/db.php.
         *
         * @since 1.3.243
         *
         * @param array $config Associative array with keys 'persistent' (bool),
         *                      'rate' (int, 0 disables pacing) and 'retries' (int).
         */
        $filtered = apply_filters('seoprostack_db_connections_config', $config);
        if (!is_array($filtered)) {
            return $config;
        }
        return array(
            'persistent' => isset($filtered['persistent']) ? (bool) $filtered['persistent'] : $config['persistent'],
            'rate'       => isset($filtered['rate']) && is_numeric($filtered['rate']) ? max(0, (int) $filtered['rate']) : $config['rate'],
            'retries'    => isset($filtered['retries']) && is_numeric($filtered['retries']) ? max(0, min(10, (int) $filtered['retries'])) : $config['retries'],
        );
    }

    /**
     * Synchronise wp-content/db.php with the current settings.
     *
     * @return array{ok:bool,action:string,state:string,note:string}
     */
    public static function sync() {
        return SEOProStack_Db_Dropin::sync(self::enabled(), self::config());
    }

    /**
     * Sync on admin_init for administrators when the drop-in needs updating or
     * removal.
     */
    public static function maybe_sync() {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (self::needs_runtime_sync() || (self::enabled() && 'outdated' === SEOProStack_Db_Dropin::inspect(self::config())['state'])) {
            self::sync();
        }
    }

    /**
     * React immediately when any of this feature's settings change.
     *
     * @param array $old Previous settings.
     * @param array $new Updated settings.
     */
    public static function settings_changed($old, $new) {
        $keys = array(self::KEY, self::PERSISTENT_KEY, self::RATE_KEY);
        foreach ($keys as $key) {
            $was = isset($old[$key]) ? $old[$key] : null;
            $now = isset($new[$key]) ? $new[$key] : null;
            if ($was !== $now) {
                self::sync();
                return;
            }
        }
    }

    /**
     * Plugin deactivated: remove our drop-in so no code of a deactivated
     * plugin runs.
     *
     * @param bool $network_wide Whether deactivated network-wide on multisite.
     */
    public static function deactivate($network_wide = false) {
        if (!is_multisite() || $network_wide || is_main_site()) {
            SEOProStack_Db_Dropin::remove();
        }
    }

    /**
     * Fast in-memory check for whether the currently active $wpdb matches
     * the feature's desired enabled state and drop-in version.
     *
     * @return bool
     */
    private static function needs_runtime_sync() {
        global $wpdb;
        $running_ours = class_exists('SEOProStack_WPDB', false) && $wpdb instanceof SEOProStack_WPDB;
        if (self::enabled()) {
            if (!$running_ours) {
                return true;
            }
            return SEOProStack_Db_Dropin::VERSION !== (int) $wpdb->sps_dropin_version;
        }
        return $running_ours;
    }

    /**
     * Render status summary inside the Server → Database connections Options panel.
     *
     * @param string $key Setting key.
     */
    public static function panel($key) {
        if (self::KEY !== $key || !SEOProStack_Settings::can_change()) {
            return;
        }
        $config = self::config();
        $disk   = SEOProStack_Db_Dropin::inspect($config);
        $stats  = SEOProStack_Db_Pacer::read_stats();
        $info   = self::runtime_info();

        echo '<div class="sps-panel-note">';
        echo '<p>' . esc_html(self::status_summary($disk, $info)) . '</p>';

        if ($stats['paced'] > 0 || $stats['retried'] > 0 || $stats['failed'] > 0) {
            /* translators: 1: paced connection count, 2: max wait ms, 3: retried count, 4: failed count */
            echo '<p>' . esc_html(sprintf(__('Account totals since reset: %1$d paced (max wait %2$d ms), %3$d retried, %4$d failed.', 'seoprostack'), $stats['paced'], $stats['max_pace_ms'], $stats['retried'], $stats['failed'])) . '</p>';
        }
        echo '<p>' . esc_html__('WP-CLI: wp seoprostack db-connections status, sync, remove or reset-stats.', 'seoprostack') . '</p>';
        echo '</div>';
    }

    /**
     * Register the Site Health test.
     *
     * @param array $tests Existing tests.
     * @return array
     */
    public static function tests($tests) {
        if (!self::enabled()) {
            return $tests;
        }
        $tests['direct'][self::TEST] = array(
            'label' => __('Database connections drop-in', 'seoprostack'),
            'test'  => array(__CLASS__, 'site_health_test'),
        );
        return $tests;
    }

    /**
     * Run the Site Health check for the managed wp-content/db.php drop-in.
     *
     * @return array
     */
    public static function site_health_test() {
        $disk = SEOProStack_Db_Dropin::inspect(self::config());
        $info = self::runtime_info();

        $result = array(
            'label'       => __('Database connection pacing and retry are active', 'seoprostack'),
            'status'      => 'good',
            'badge'       => array(
                'label' => __('Performance', 'seoprostack'),
                'color' => 'blue',
            ),
            'description' => '<p>' . esc_html(self::status_summary($disk, $info)) . '</p>',
            'actions'     => '',
            'test'        => self::TEST,
        );

        if ('broken_symlink' === $disk['state'] || 'unwritable' === $disk['state']) {
            $result['status']         = 'recommended';
            $result['badge']['color'] = 'orange';
            $result['label']          = __('Database connections drop-in could not be installed', 'seoprostack');
        } elseif ('foreign' === $disk['state'] || 'symlink' === $disk['state']) {
            $result['label'] = __('Another database drop-in (wp-content/db.php) is active', 'seoprostack');
        } elseif ('missing' === $disk['state'] || 'outdated' === $disk['state']) {
            $result['status']         = 'recommended';
            $result['badge']['color'] = 'orange';
            $result['label']          = __('Database connections drop-in needs syncing', 'seoprostack');
        }

        return $result;
    }

    /**
     * WP-CLI entry point: `wp seoprostack db-connections [status|sync|remove|reset-stats]`.
     *
     * ## OPTIONS
     *
     * [<command>]
     * : status (default), sync, remove or reset-stats.
     *
     * @param array $args Positional arguments.
     */
    public static function cli($args) {
        $command = isset($args[0]) ? (string) $args[0] : 'status';

        if ('sync' === $command) {
            $res = self::sync();
            if ($res['ok']) {
                WP_CLI::success(sprintf('wp-content/db.php: %s (state=%s).', $res['action'], $res['state']));
            } else {
                WP_CLI::warning(sprintf('wp-content/db.php: %s (state=%s) %s', $res['action'], $res['state'], $res['note']));
            }
            return;
        }

        if ('remove' === $command) {
            $info = SEOProStack_Db_Dropin::inspect();
            if (in_array($info['state'], array('foreign', 'symlink', 'broken_symlink'), true)) {
                WP_CLI::warning($info['note']);
                return;
            }
            if (SEOProStack_Db_Dropin::remove()) {
                WP_CLI::success('Removed SEO Pro Stack wp-content/db.php drop-in (if present).');
            } else {
                WP_CLI::error('Could not remove wp-content/db.php.');
            }
            return;
        }

        if ('reset-stats' === $command) {
            if (SEOProStack_Db_Pacer::reset_stats()) {
                WP_CLI::success('Reset per-UID database connection pacing stats.');
            } else {
                WP_CLI::error('Could not reset pacing stats.');
            }
            return;
        }

        if ('status' !== $command) {
            WP_CLI::error('Usage: wp seoprostack db-connections [status|sync|remove|reset-stats]');
            return;
        }

        $config = self::config();
        $disk   = SEOProStack_Db_Dropin::inspect($config);
        $info   = self::runtime_info();
        $stats  = SEOProStack_Db_Pacer::read_stats();

        $rows = array(
            array('field' => 'enabled', 'value' => self::enabled() ? 'yes' : 'no'),
            array('field' => 'dropin_state', 'value' => $disk['state']),
            array('field' => 'dropin_path', 'value' => $disk['path']),
            array('field' => 'runtime_active', 'value' => $info['active'] ? 'yes' : 'no'),
            array('field' => 'persistent_setting', 'value' => $config['persistent'] ? 'yes' : 'no'),
            array('field' => 'persistent_ini', 'value' => $info['persistent_ini'] ? 'yes' : 'no'),
            array('field' => 'rate_limit', 'value' => $config['rate'] . '/s'),
            array('field' => 'active_window_conns', 'value' => (string) SEOProStack_Db_Pacer::active_count()),
            array('field' => 'uid', 'value' => (string) SEOProStack_Db_Pacer::uid()),
            array('field' => 'pace_file', 'value' => SEOProStack_Db_Pacer::pace_path()),
            array('field' => 'paced_total', 'value' => (string) $stats['paced']),
            array('field' => 'max_pace_ms', 'value' => (string) $stats['max_pace_ms']),
            array('field' => 'retried_total', 'value' => (string) $stats['retried']),
            array('field' => 'fallbacks_total', 'value' => (string) $stats['fallbacks']),
            array('field' => 'failed_total', 'value' => (string) $stats['failed']),
            array('field' => 'last_errno', 'value' => (string) $stats['last_errno']),
        );
        if ('' !== $disk['target']) {
            $rows[] = array('field' => 'symlink_target', 'value' => $disk['target']);
        }
        if ('' !== $disk['note']) {
            $rows[] = array('field' => 'note', 'value' => $disk['note']);
        }
        WP_CLI\Utils\format_items('table', $rows, array('field', 'value'));
    }

    /**
     * Runtime info from the active $wpdb instance, if ours.
     *
     * @return array{active:bool,persistent_ini:bool,persistent_used:bool,reused:bool,rate_limit:int}
     */
    private static function runtime_info() {
        global $wpdb;
        if (class_exists('SEOProStack_WPDB', false) && $wpdb instanceof SEOProStack_WPDB) {
            $info = $wpdb->sps_info();
            return array(
                'active'          => true,
                'persistent_ini'  => $info['persistent_ini'],
                'persistent_used' => $info['persistent_used'],
                'reused'          => $info['reused'],
                'rate_limit'      => $info['rate_limit'],
            );
        }
        $ini_val = ini_get('mysqli.allow_persistent');
        $ini_on  = false !== $ini_val && in_array(strtolower(trim((string) $ini_val)), array('1', 'on', 'true', 'yes'), true);
        return array(
            'active'          => false,
            'persistent_ini'  => $ini_on,
            'persistent_used' => false,
            'reused'          => false,
            'rate_limit'      => (int) SEOProStack_Settings::get(self::RATE_KEY),
        );
    }

    /**
     * Human-readable one-line status for the panel and Site Health.
     *
     * @param array $disk Drop-in inspection result.
     * @param array $info Runtime info.
     * @return string
     */
    private static function status_summary(array $disk, array $info) {
        if ('broken_symlink' === $disk['state']) {
            /* translators: %s: broken symlink target path */
            return sprintf(__('A broken symlink at wp-content/db.php (pointing to %s) blocks installation. Remove the stale symlink to activate Database connections.', 'seoprostack'), $disk['target']);
        }
        if ('foreign' === $disk['state'] || 'symlink' === $disk['state']) {
            return __('Another plugin or host already provides wp-content/db.php; SEO Pro Stack leaves it untouched.', 'seoprostack');
        }
        if ('unwritable' === $disk['state']) {
            return __('wp-content is not writable, so wp-content/db.php could not be installed.', 'seoprostack');
        }
        if (!self::enabled()) {
            return __('Switched off; wp-content/db.php is not installed.', 'seoprostack');
        }
        if ('active' === $disk['state'] && $info['active']) {
            $mode = $info['persistent_used']
                ? ($info['reused'] ? __('persistent connection reused', 'seoprostack') : __('persistent connection opened', 'seoprostack'))
                : __('non-persistent connection', 'seoprostack');
            /* translators: 1: connection mode, 2: rate limit per second */
            return sprintf(__('Active via wp-content/db.php (%1$s; account pace limit %2$d new connections/s).', 'seoprostack'), $mode, (int) $info['rate_limit']);
        }
        if ('active' === $disk['state']) {
            return __('wp-content/db.php is installed and will take effect on the next request.', 'seoprostack');
        }
        return __('wp-content/db.php will be synced on the next admin save, cron run or WP-CLI sync.', 'seoprostack');
    }
}
