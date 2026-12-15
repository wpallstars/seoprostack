<?php
/**
 * Workarounds for other plugins that block WordPress updates or auto-updates.
 *
 * Kept out of the WordPress.org build (.distignore-wporg) because WordPress.org
 * plugins may not filter update transients or auto_update_* hooks. Loaded only
 * in GitHub builds, while Fixes for other plugins (SEOProStack_Plugin_Fixes)
 * is on: nothing is stored and no other plugin's settings are changed.
 *
 * - GPLVault Updater (checked with 5.3.10): GPLVault_Items::update_check()
 *   strips every plugin in its catalogue from WordPress.org update checks, and
 *   GPLVault_Items::update_plugins() (priority PHP_INT_MAX) overwrites or
 *   deletes update offers whenever the installed version is at or above its
 *   cached version. When its mirror of a free WordPress.org plugin (such as
 *   Kadence Blocks, Rank Math SEO or TranslatePress - Multilingual) lags, or
 *   an isolated site blocks GPLVault's server, WordPress.org updates vanish,
 *   and newer licensed vendor offers (such as Kadence Pro) are deleted too.
 *   Free WordPress.org plugins (no custom Update URI, a readme.txt file and a
 *   non-Pro name and slug) stay in the WordPress.org check, and GPLVault no
 *   longer deletes or downgrades a strictly newer offer that already has a
 *   download package. Paid plugins without readme.txt (such as Hreflang
 *   Manager Pro or Readabler) stay excluded from WordPress.org to avoid
 *   colliding with a Lite plugin of the same slug.
 * - TranslatePress - Business (checked with 1.9.0 and 1.9.2 from GPLVault):
 *   its repackaged index.php adds an auto_update_plugin closure at priority 99
 *   returning false for translatepress-business, stopping WordPress from
 *   auto-updating it even when auto-updates are enabled on the Plugins screen
 *   and GPLVault supplies the deferred download package. During a background
 *   update run, that refusal is undone when the plugin is in
 *   auto_update_plugins and carries a GPLVault deferred download package.
 *   Later holds (Delay automatic updates) and host switches still apply.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 */

if (!defined('ABSPATH')) {
    exit;
}

class SEOProStack_Update_Fixes {

    /** TranslatePress - Business plugin basename. */
    const TRP_BUSINESS = 'translatepress-business/index.php';

    /**
     * Plugins stripped from the current WordPress.org update check request
     * before GPLVault_Items::update_check() ran at priority 5.
     *
     * @var array<string, mixed>
     */
    private static $wporg_plugins = array();

    /**
     * Plugin update offers snapshotted before GPLVault_Items::update_plugins(),
     * keyed by hook name => plugin file => offer object.
     *
     * @var array<string, array<string, object>>
     */
    private static $plugin_offers = array();

    /**
     * Theme update offers snapshotted before GPLVault_Items::update_themes(),
     * keyed by hook name => theme stylesheet => offer array.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private static $theme_offers = array();

    /**
     * Register hooks while Fixes for other plugins is on.
     */
    public static function boot() {
        if (!SEOProStack_Plugin_Fixes::enabled()) {
            return;
        }
        // Around GPLVault_Items::update_check() (priority 5).
        add_filter('http_request_args', array(__CLASS__, 'gv_snapshot_wporg_check'), 4, 2);
        add_filter('http_request_args', array(__CLASS__, 'gv_restore_free_wporg_check'), 6, 2);
        // Attach transient wrappers at the end of init so our PHP_INT_MAX
        // callback always runs after GPLVault_Items::update_plugins().
        add_action('init', array(__CLASS__, 'attach_late'), PHP_INT_MAX);
        // Right after TranslatePress - Business's priority-99 closure, before
        // SEOProStack_Github_Updates::only_github_plugin (PHP_INT_MAX - 1) and
        // SEOProStack_Update_Delay (PHP_INT_MAX).
        add_filter('auto_update_plugin', array(__CLASS__, 'trp_business_auto_update'), 100, 2);
    }

    /**
     * Attach transient snapshot/restore filters after GPLVault_Items::init().
     */
    public static function attach_late() {
        if (!class_exists('GPLVault_Items', false)) {
            return;
        }
        foreach (array('pre_set_site_transient_update_plugins', 'pre_set_transient_update_plugins', 'site_transient_update_plugins') as $hook) {
            add_filter($hook, array(__CLASS__, 'gv_snapshot_plugin_offers'), PHP_INT_MAX - 1, 1);
            add_filter($hook, array(__CLASS__, 'gv_restore_newer_plugin_offers'), PHP_INT_MAX, 1);
        }
        foreach (array('pre_set_site_transient_update_themes', 'pre_set_transient_update_themes', 'site_transient_update_themes') as $hook) {
            add_filter($hook, array(__CLASS__, 'gv_snapshot_theme_offers'), 999999998, 1);
            add_filter($hook, array(__CLASS__, 'gv_restore_newer_theme_offers'), 1000000000, 1);
        }
    }

    /**
     * Snapshot the plugin payload sent to WordPress.org before GPLVault trims it.
     *
     * @param array<string, mixed> $args HTTP request arguments.
     * @param string               $url  Request URL.
     * @return array<string, mixed>
     */
    public static function gv_snapshot_wporg_check($args, $url = '') {
        self::$wporg_plugins = array();
        if (!class_exists('GPLVault_Items', false) || !is_string($url)
            || false === strpos($url, '//api.wordpress.org/plugins/update-check/1.1/')) {
            return $args;
        }
        if (!isset($args['body']) || !is_array($args['body'])
            || !isset($args['body']['plugins']) || !is_string($args['body']['plugins'])) {
            return $args;
        }
        $decoded = json_decode($args['body']['plugins']);
        if (is_object($decoded) && isset($decoded->plugins) && is_object($decoded->plugins)) {
            self::$wporg_plugins = get_object_vars($decoded->plugins);
        }
        return $args;
    }

    /**
     * Put free WordPress.org plugins back into the update check request when
     * GPLVault stripped them. Paid plugins without readme.txt or with Pro/
     * Premium/Business headers stay excluded so they never match a Lite slug.
     *
     * @param array<string, mixed> $args HTTP request arguments.
     * @param string               $url  Request URL.
     * @return array<string, mixed>
     */
    public static function gv_restore_free_wporg_check($args, $url = '') {
        if (empty(self::$wporg_plugins)) {
            return $args;
        }
        $before = self::$wporg_plugins;
        self::$wporg_plugins = array();
        if (!is_string($url) || false === strpos($url, '//api.wordpress.org/plugins/update-check/1.1/')
            || !isset($args['body']) || !is_array($args['body'])
            || !isset($args['body']['plugins']) || !is_string($args['body']['plugins'])) {
            return $args;
        }
        $decoded = json_decode($args['body']['plugins']);
        if (!is_object($decoded) || !isset($decoded->plugins) || !is_object($decoded->plugins)) {
            return $args;
        }
        $changed = false;
        foreach ($before as $file => $plugin_data) {
            if (isset($decoded->plugins->$file)) {
                continue;
            }
            $meta = is_object($plugin_data) ? get_object_vars($plugin_data) : (is_array($plugin_data) ? $plugin_data : array());
            if (self::is_free_wporg_plugin((string) $file, $meta)) {
                $decoded->plugins->$file = $plugin_data;
                $changed = true;
            }
        }
        if ($changed) {
            $encoded = wp_json_encode($decoded);
            if (is_string($encoded)) {
                $args['body']['plugins'] = $encoded;
            }
        }
        return $args;
    }

    /**
     * Snapshot valid non-GPLVault plugin update offers before GPLVault runs.
     *
     * @param mixed $transient Update plugins transient.
     * @return mixed
     */
    public static function gv_snapshot_plugin_offers($transient) {
        $hook = (string) current_filter();
        self::$plugin_offers[$hook] = array();
        if (!is_object($transient) || empty($transient->response) || !is_array($transient->response)) {
            return $transient;
        }
        foreach ($transient->response as $file => $offer) {
            if (!is_string($file) || !is_object($offer)) {
                continue;
            }
            $ver = isset($offer->new_version) && is_string($offer->new_version) ? $offer->new_version : '';
            $pkg = isset($offer->package) && is_string($offer->package) ? $offer->package : '';
            if ('' === $ver || '' === $pkg || false !== strpos($pkg, 'gv_delayed_download')) {
                continue;
            }
            self::$plugin_offers[$hook][$file] = clone $offer;
        }
        return $transient;
    }

    /**
     * Restore any valid plugin update offer that is strictly newer than both
     * the installed version and whatever GPLVault left in the transient.
     *
     * @param mixed $transient Update plugins transient.
     * @return mixed
     */
    public static function gv_restore_newer_plugin_offers($transient) {
        $hook = (string) current_filter();
        if (empty(self::$plugin_offers[$hook])) {
            return $transient;
        }
        $saved = self::$plugin_offers[$hook];
        unset(self::$plugin_offers[$hook]);
        if (!($transient instanceof stdClass)) {
            return $transient;
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = get_plugins();
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : array();
        foreach ($saved as $file => $prior) {
            if (!isset($installed[$file]['Version']) || !is_string($installed[$file]['Version'])) {
                continue;
            }
            $prior_ver = isset($prior->new_version) && is_string($prior->new_version) ? $prior->new_version : '';
            if ('' === $prior_ver || !version_compare($prior_ver, $installed[$file]['Version'], '>')) {
                continue;
            }
            if (isset($prior->id) && is_string($prior->id) && 0 === strpos($prior->id, 'w.org/plugins/')
                && !self::is_free_wporg_plugin($file, $installed[$file])) {
                continue;
            }
            $cur = $response[$file] ?? null;
            $cur_ver = is_object($cur) && isset($cur->new_version) && is_string($cur->new_version) ? $cur->new_version : '';
            if ('' === $cur_ver || version_compare($prior_ver, $cur_ver, '>')) {
                $response[$file] = $prior;
            }
        }
        $transient->response = $response;
        return $transient;
    }

    /**
     * Snapshot valid non-GPLVault theme update offers before GPLVault runs.
     *
     * @param mixed $transient Update themes transient.
     * @return mixed
     */
    public static function gv_snapshot_theme_offers($transient) {
        $hook = (string) current_filter();
        self::$theme_offers[$hook] = array();
        if (!is_object($transient) || empty($transient->response) || !is_array($transient->response)) {
            return $transient;
        }
        foreach ($transient->response as $slug => $offer) {
            if (!is_string($slug) || !is_array($offer)) {
                continue;
            }
            $ver = isset($offer['new_version']) && is_string($offer['new_version']) ? $offer['new_version'] : '';
            $pkg = isset($offer['package']) && is_string($offer['package']) ? $offer['package'] : '';
            if ('' === $ver || '' === $pkg || false !== strpos($pkg, 'gv_delayed_download')) {
                continue;
            }
            self::$theme_offers[$hook][$slug] = $offer;
        }
        return $transient;
    }

    /**
     * Restore any valid theme update offer that is strictly newer than both
     * the installed version and whatever GPLVault left in the transient.
     *
     * @param mixed $transient Update themes transient.
     * @return mixed
     */
    public static function gv_restore_newer_theme_offers($transient) {
        $hook = (string) current_filter();
        if (empty(self::$theme_offers[$hook])) {
            return $transient;
        }
        $saved = self::$theme_offers[$hook];
        unset(self::$theme_offers[$hook]);
        if (!($transient instanceof stdClass)) {
            return $transient;
        }
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : array();
        foreach ($saved as $slug => $prior) {
            $theme = wp_get_theme($slug);
            if (!$theme->exists()) {
                continue;
            }
            $inst_ver = (string) $theme->get('Version');
            $prior_ver = isset($prior['new_version']) && is_string($prior['new_version']) ? $prior['new_version'] : '';
            if ('' === $prior_ver || !version_compare($prior_ver, $inst_ver, '>')) {
                continue;
            }
            $cur = $response[$slug] ?? null;
            $cur_ver = is_array($cur) && isset($cur['new_version']) && is_string($cur['new_version']) ? $cur['new_version'] : '';
            if ('' === $cur_ver || version_compare($prior_ver, $cur_ver, '>')) {
                $response[$slug] = $prior;
            }
        }
        $transient->response = $response;
        return $transient;
    }

    /**
     * Undo TranslatePress - Business's priority-99 refusal to auto-update when
     * the site enabled auto-updates for it and GPLVault supplies the package.
     *
     * @param mixed $update Earlier auto-update decision.
     * @param mixed $item   Plugin update offer.
     * @return mixed
     */
    public static function trp_business_auto_update($update, $item) {
        if (false !== $update || !doing_action('wp_maybe_auto_update')
            || !is_object($item) || !isset($item->plugin, $item->package)
            || self::TRP_BUSINESS !== $item->plugin || !is_string($item->package)
            || false === strpos($item->package, 'gv_delayed_download')) {
            return $update;
        }
        $enabled = (array) get_site_option('auto_update_plugins', array());
        return in_array(self::TRP_BUSINESS, $enabled, true) ? true : $update;
    }

    /**
     * Whether an installed plugin looks like a genuine free WordPress.org
     * plugin rather than a paid edition that could share a Lite plugin's slug.
     *
     * @param string               $file Plugin basename (slug/file.php).
     * @param array<string, mixed> $meta Plugin headers (Name, UpdateURI).
     * @return bool
     */
    private static function is_free_wporg_plugin($file, $meta) {
        if (false === strpos($file, '/')) {
            return false;
        }
        $slug = dirname($file);
        if ('' === $slug || '.' === $slug
            || preg_match('/-(pro|premium|business|developer|agency|plus|enterprise)$/i', $slug)) {
            return false;
        }
        $uri = isset($meta['UpdateURI']) && is_string($meta['UpdateURI']) ? trim($meta['UpdateURI']) : '';
        if ('' !== $uri && 'false' !== strtolower($uri)) {
            $host = strtolower((string) wp_parse_url($uri, PHP_URL_HOST));
            if ('wordpress.org' !== $host && 'w.org' !== $host) {
                return false;
            }
        }
        $name = isset($meta['Name']) && is_string($meta['Name']) ? $meta['Name'] : '';
        if ('' !== $name && preg_match('/\b(pro|premium|business|developer|agency|plus|enterprise)\b/i', $name)) {
            return false;
        }
        return is_file(WP_PLUGIN_DIR . '/' . $slug . '/readme.txt');
    }
}
