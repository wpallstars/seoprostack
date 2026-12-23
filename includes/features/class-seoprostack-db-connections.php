<?php
/**
 * Database connections: keep shared-hosting accounts under their per-second
 * new MySQL connection limit and recover cleanly from transient connection
 * refusals.
 *
 * Installs a managed, fail-open wp-content/db.php drop-in (SEOProStack_WPDB)
 * that reuses persistent mysqli connections in web PHP workers (never CLI),
 * paces brand-new connections per Linux UID, and retries transient refusal and
 * limit errors with jittered backoff. Never overwrites third-party drop-ins or
 * symlinks; configured from the main site on multisite.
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

require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-db-host.php';
require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-db-pacer.php';
require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-db-dropin.php';

class SEOProStack_Db_Connections extends SEOProStack_Feature {

    /** Master switch setting key. */
    const KEY = 'db_connections';

    /** Child setting: persistent web connections ('p:'). */
    const PERSISTENT_KEY = 'db_connections_persistent';

    /** Child setting: per-UID new connections per second limit (0 = off). */
    const RATE_KEY = 'db_connections_rate';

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
        require_once __DIR__ . '/class-seoprostack-db-connections-admin.php';
        add_action('seoprostack_settings_changed', array(__CLASS__, 'settings_changed'), 10, 2);
        add_filter('site_status_tests', array('SEOProStack_Db_Connections_Admin', 'tests'));
        self::boot_admin();
        self::boot_cli_and_cron();
    }

    /** Register admin panel and admin_init sync hooks. */
    private static function boot_admin() {
        if (is_admin() && !wp_doing_ajax()) {
            add_action('admin_init', array(__CLASS__, 'maybe_sync'));
            add_action('seoprostack_setting_panel', array('SEOProStack_Db_Connections_Admin', 'panel'));
        }
    }

    /** Sync on WP-CLI/cron when needed and register the WP-CLI command. */
    private static function boot_cli_and_cron() {
        $is_cli = defined('WP_CLI') && WP_CLI;
        if (($is_cli || wp_doing_cron()) && self::needs_runtime_sync()) {
            self::sync();
        }
        if ($is_cli) {
            require_once __DIR__ . '/class-seoprostack-db-connections-cli.php';
            WP_CLI::add_command('seoprostack db-connections', array('SEOProStack_Db_Connections_Cli', 'run'));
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
            'rate'       => SEOProStack_Db_Host::int_val($filtered, 'rate', $config['rate'], 0, 5000),
            'retries'    => SEOProStack_Db_Host::int_val($filtered, 'retries', $config['retries'], 0, 10),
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
     * Sync on admin_init for administrators when the drop-in needs updating or removal.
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
        foreach (array(self::KEY, self::PERSISTENT_KEY, self::RATE_KEY) as $key) {
            $was = isset($old[$key]) ? $old[$key] : null;
            $now = isset($new[$key]) ? $new[$key] : null;
            if ($was !== $now) {
                self::sync();
                return;
            }
        }
    }

    /**
     * Plugin deactivated: remove our drop-in so no code of a deactivated plugin runs.
     *
     * @param bool $network_wide Whether deactivated network-wide on multisite.
     */
    public static function deactivate($network_wide = false) {
        if (!is_multisite() || $network_wide || is_main_site()) {
            SEOProStack_Db_Dropin::remove();
        }
    }

    /**
     * Runtime info from the active $wpdb instance, if ours.
     *
     * @return array{active:bool,persistent_ini:bool,persistent_used:bool,reused:bool,rate_limit:int}
     */
    public static function runtime_info() {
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
        return array(
            'active'          => false,
            'persistent_ini'  => SEOProStack_Db_Host::ini_bool('mysqli.allow_persistent'),
            'persistent_used' => false,
            'reused'          => false,
            'rate_limit'      => (int) SEOProStack_Settings::get(self::RATE_KEY),
        );
    }

    /**
     * Fast in-memory check for whether $wpdb matches desired drop-in state.
     *
     * @return bool
     */
    private static function needs_runtime_sync() {
        global $wpdb;
        $running_ours = class_exists('SEOProStack_WPDB', false) && $wpdb instanceof SEOProStack_WPDB;
        if (!self::enabled()) {
            return $running_ours;
        }
        return !$running_ours || SEOProStack_Db_Dropin::VERSION !== (int) $wpdb->sps_dropin_version;
    }
}
