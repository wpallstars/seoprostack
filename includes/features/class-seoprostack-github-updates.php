<?php
/**
 * Updates from GitHub: the setting for the shared GitHub updater
 * (includes/github-updater/), which adds GitHub releases of SEO Pro Stack
 * and of any other plugin that names its GitHub repository to WordPress's
 * own update check.
 *
 * Only in builds made from GitHub releases. The WordPress.org build leaves
 * this file and the updater out (see SEOProStack_Setup::OPTIONAL_FEATURES
 * and .distignore-wporg), because plugins hosted there may not install or
 * update code from anywhere else.
 *
 * Other plugins may carry a copy of the updater too; the newest copy on the
 * site runs, so this drives it through its filters only:
 *
 * - Off: no plugin is updated from GitHub (`wpallstars_github_updater_enabled`).
 * - "Early updates from GitHub" (`wpallstars_github_updater_early`).
 * - "Auto-update plugins from GitHub", on by default: WordPress auto-updates
 *   the plugins the updater serves (`auto_update_plugin`). This file is in
 *   GitHub builds only, as the update rule in STANDARDS.md asks.
 * - Reports host background-update blocks in settings and Site Health.
 * - An off-by-default opt-in bypasses automatic_updater_disabled for GitHub
 *   packages only: core and non-served plugins/themes cannot auto-update.
 *   Translations keep the host policy; file-modification and VCS safeguards
 *   and the later Delay automatic updates holds still apply.
 * - Its off-by-default child widens the override to every plugin and theme
 *   whose own auto-update toggle is on (#1691, #1786): Hostinger Smart Auto
 *   Updates turns WordPress's updater off and its own updater left
 *   WordPress.org plugins with security fixes and parent themes un-updated.
 *   Core and translations keep the host's choice; the Plugins and Themes
 *   screens show WordPress's toggles again.
 * - SEOPROSTACK_GITHUB_TOKEN and the `seoprostack_github_token` and
 *   `seoprostack_github_plugins` filters, from before the updater was
 *   shared, still work.
 * - Replaces Git Updater: while Git Updater is active, the updater waits and
 *   Git Updater keeps doing the job; this keeps SEO Pro Stack on its GitHub
 *   releases when asked to, and fixes Git Updater's error cache for it.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 * @since 0.5.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SEOProStack_Github_Updates extends SEOProStack_Feature {

    const KEY   = 'github_updates';
    const EARLY = 'github_early_updates';
    const AUTO  = 'github_auto_updates';
    const KEEP  = 'github_keep_auto_updates';
    const KEEP_TOGGLED = 'github_keep_toggled_auto_updates';

    /** @var bool Read the host policy without our opt-in masking it. */
    private static $checking_host = false;

    /** @var bool Unmasked host decision from the current updater check. */
    private static $host_disabled = false;

    /**
     * Settings.
     *
     * @return array
     */
    public static function settings() {
        return array(
            self::KEY   => array(
                'type'        => 'bool',
                // On by default at the owner's request: without it, copies
                // installed from GitHub would never hear of a new version.
                'default'     => true,
                'tab'         => 'maintenance',
                'label'       => __('Updates from GitHub', 'seoprostack'),
                'description' => __('New releases of SEO Pro Stack, and of other plugins that name their GitHub repository, show on the Updates screen like any other update. Auto-updates work too. GitHub is asked at most twice a day.', 'seoprostack'),
                'replaces'    => array('git-updater' => 'Git Updater'),
            ),
            self::EARLY => array(
                'type'        => 'bool',
                'default'     => false,
                'parent'      => self::KEY,
                'label'       => __('Early updates from GitHub', 'seoprostack'),
                'description' => __('For plugins that are also on WordPress.org: take each version from GitHub as soon as it is released, instead of waiting for WordPress.org.', 'seoprostack'),
            ),
            self::AUTO  => array(
                'type'        => 'bool',
                // On by default at the owner's request: a plugin installed
                // from GitHub whose own auto-update toggle was never turned
                // on falls behind without anyone noticing.
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Auto-update plugins from GitHub', 'seoprostack'),
                'description' => __('WordPress installs new GitHub releases of these plugins by itself, as it does for plugins with auto-updates on. Other plugins keep their own auto-update choice. Switch off to choose per plugin on the Plugins screen.', 'seoprostack'),
            ),
            self::KEEP => array(
                'type'        => 'bool',
                'default'     => false,
                // On the Updates from GitHub card: the settings screen and
                // network settings show one level of child settings only, so
                // a child of AUTO never appeared (#1691). It works only
                // while Auto-update plugins from GitHub is on.
                'parent'      => self::KEY,
                'label'       => __('Keep GitHub auto-updates on when the host turns background updates off', 'seoprostack'),
                'description' => __('Needs Auto-update plugins from GitHub. Let WordPress auto-update plugins served by the shared GitHub updater and themes served by the shared GitHub theme updater, despite the host’s background-update switch. While on, core and all other plugins and themes cannot auto-update through WordPress. Translation filters and update holds stay in place. Switching off restores the host’s choice.', 'seoprostack'),
            ),
            self::KEEP_TOGGLED => array(
                'type'        => 'bool',
                'default'     => false,
                'parent'      => self::KEY,
                'label'       => __('Also for plugins and themes whose auto-updates are on', 'seoprostack'),
                'description' => __('Needs the setting above. Every plugin and theme with auto-updates on (Plugins and Themes screens) auto-updates too, from WordPress.org or its own updater, and those screens show the auto-update links again. Use this when the host’s own updater leaves plugin or parent theme updates waiting, as Hostinger’s Smart auto-updates can. Core and translations keep the host’s choice; update holds and other plugins’ auto-update filters still apply.', 'seoprostack'),
            ),
        );
    }

    /**
     * Register hooks.
     */
    public static function boot() {
        $update_fixes = dirname(__DIR__) . '/class-seoprostack-update-fixes.php';
        if (is_file($update_fixes)) {
            require_once $update_fixes;
            SEOProStack_Update_Fixes::boot();
        }
        if (!self::enabled()) {
            // Switched off, or waiting for Git Updater: the shared updater
            // stays off, whichever plugin's copy runs.
            add_filter('wpallstars_github_updater_enabled', '__return_false', 100);
            // While Git Updater does the job, keep this plugin on its GitHub
            // releases when asked to, and stop it asking GitHub on every page.
            if (self::switched_on() && SEOProStack_Settings::get(self::EARLY)) {
                add_filter('gu_override_dot_org', array(__CLASS__, 'git_updater_override'));
            }
            add_filter('pre_update_site_option_' . self::error_cache_key(), array(__CLASS__, 'renew_error_cache'));
            return;
        }
        if (SEOProStack_Settings::get(self::EARLY)) {
            add_filter('wpallstars_github_updater_early', '__return_true');
        }
        if (SEOProStack_Settings::get(self::AUTO)) {
            add_filter('auto_update_plugin', array(__CLASS__, 'auto_update'), 10, 2);
            add_filter('site_status_tests', array(__CLASS__, 'tests'), 100);
            add_action('seoprostack_setting_panel', array(__CLASS__, 'panel'));
            add_action('seoprostack_network_setting_panel', array(__CLASS__, 'panel'));
            if (SEOProStack_Settings::get(self::KEEP)) {
                // Leave PHP_INT_MAX to the update-delay safety vetoes.
                add_filter('automatic_updater_disabled', array(__CLASS__, 'updater_disabled'), PHP_INT_MAX - 1);
                add_filter('auto_update_plugin', array(__CLASS__, 'only_github_plugin'), PHP_INT_MAX - 1, 2);
                add_filter('auto_update_theme', array(__CLASS__, 'only_github_theme'), PHP_INT_MAX - 1, 2);
                add_filter('auto_update_translation', array(__CLASS__, 'translation_update'), PHP_INT_MAX - 1);
                foreach (array('auto_update_core', 'allow_minor_auto_core_updates', 'allow_major_auto_core_updates', 'allow_dev_auto_core_updates') as $hook) {
                    add_filter($hook, '__return_false', PHP_INT_MAX - 1);
                }
                if (SEOProStack_Settings::get(self::KEEP_TOGGLED)) {
                    // After a host's blanket "no" at 10 (must-use plugins
                    // register first), before other plugins' later filters.
                    add_filter('auto_update_plugin', array(__CLASS__, 'toggled_plugin'), 11, 2);
                    add_filter('auto_update_theme', array(__CLASS__, 'toggled_theme'), 11, 2);
                }
            }
        }
        add_filter('wpallstars_github_token', array(__CLASS__, 'token'), 5, 2);
        add_filter('wpallstars_github_plugins', array(__CLASS__, 'plugins'), 5);
    }

    /**
     * Auto-update plugins from GitHub: WordPress auto-updates every plugin
     * the shared updater serves, whatever its own toggle on the Plugins
     * screen says. Other plugins keep their choice, and the
     * `auto_update_plugins` option is never written, so switching this off
     * brings each plugin's own choice back. WordPress's own off switches
     * (AUTOMATIC_UPDATER_DISABLED, automatic_updater_disabled) and plugins
     * filtering later still win, unless the separate host override is chosen.
     *
     * @param mixed $update Whether to auto-update, so far.
     * @param mixed $item   The update offer (or, on the Plugins screen, the
     *                      plugin's details), with its `plugin` file.
     * @return mixed
     */
    public static function auto_update($update, $item) {
        // plugins() is public in every copy since the updater was shared.
        if (!is_object($item) || !isset($item->plugin) || !is_string($item->plugin)
            || !class_exists('WPAllStars_GitHub_Updater')) {
            return $update;
        }
        $served = WPAllStars_GitHub_Updater::plugins();
        return isset($served[$item->plugin]) ? true : $update;
    }

    /**
     * Override only core's filterable switch, not its file/VCS safeguards.
     *
     * @param bool $disabled Host's decision.
     * @return bool
     */
    public static function updater_disabled($disabled) {
        if (self::$checking_host) {
            return $disabled;
        }
        self::$host_disabled = (bool) $disabled;
        return false;
    }

    /**
     * Keep translations under the host policy without probing it again.
     *
     * @param mixed $update Earlier translation decision.
     * @return mixed
     */
    public static function translation_update($update) {
        return self::$host_disabled ? false : $update;
    }

    /**
     * @param mixed $update Earlier decision.
     * @param mixed $item Plugin offer.
     * @return bool|null
     */
    public static function only_github_plugin($update, $item) {
        // A registered plugin may still take its release from WordPress.org
        // when Early updates is off. Allow only the shared updater's offer,
        // unless the toggled-plugins child already decided for the rest.
        if (!is_object($item) || !isset($item->id) || !is_string($item->id)
            || 0 !== strpos($item->id, 'github.com/')) {
            return SEOProStack_Settings::get(self::KEEP_TOGGLED) ? (null === $update ? null : (bool) $update) : false;
        }
        return (bool) self::auto_update(false, $item);
    }

    /**
     * Also for plugins whose auto-updates are on: undo a host's blanket "no"
     * for each plugin in WordPress's own `auto_update_plugins` list. During
     * the background update run that list decides; on the Plugins screen
     * (where WordPress asks this filter with no decision, and any answer
     * hides the toggle) the answer is "not forced", so WordPress shows its
     * own enable/disable link for that same list. A "yes" from earlier
     * filters stays; later filters and the update hold still decide after.
     *
     * @param mixed $update Earlier decision.
     * @param mixed $item   Plugin offer or the plugin's details.
     * @return mixed
     */
    public static function toggled_plugin($update, $item) {
        if (true === $update || !is_object($item) || !isset($item->plugin) || !is_string($item->plugin)) {
            return $update;
        }
        if (!doing_action('wp_maybe_auto_update')) {
            return null;
        }
        return in_array($item->plugin, (array) get_site_option('auto_update_plugins', array()), true) ? true : $update;
    }

    /**
     * Also for themes whose auto-updates are on: undo a host's blanket "no"
     * for each theme in WordPress's own `auto_update_themes` list, matching
     * toggled_plugin().
     *
     * @param mixed $update Earlier decision.
     * @param mixed $item   Theme offer or theme details.
     * @return mixed
     */
    public static function toggled_theme($update, $item) {
        if (true === $update || !is_object($item) || !isset($item->theme) || !is_string($item->theme)) {
            return $update;
        }
        if (!doing_action('wp_maybe_auto_update')) {
            return null;
        }
        return in_array($item->theme, (array) get_site_option('auto_update_themes', array()), true) ? true : $update;
    }

    /**
     * @param mixed $update Earlier decision.
     * @param mixed $item Theme offer.
     * @return bool|null
     */
    public static function only_github_theme($update, $item) {
        $themes = array('WPAllStars_GitHub_Theme_Updater', 'themes');
        if (is_object($item) && isset($item->theme) && is_string($item->theme)
            && is_callable($themes)) {
            $served = call_user_func($themes);
            if (isset($served[$item->theme])) {
                return true;
            }
        }
        return SEOProStack_Settings::get(self::KEEP_TOGGLED) ? (null === $update ? null : (bool) $update) : false;
    }

    /**
     * Check lazily on settings/Site Health, never on public requests.
     *
     * @return string Plain text; empty when the host allows background updates.
     */
    private static function host_notice() {
        if (!class_exists('WP_Automatic_Updater')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
        }
        self::$checking_host = true;
        try {
            $disabled = (new WP_Automatic_Updater())->is_disabled();
            if (!$disabled && wp_is_auto_update_enabled_for_type('plugin')) {
                return '';
            }
        } finally {
            self::$checking_host = false;
        }
        $sources = self::host_controls();
        $message = __('Without the GitHub-only override, the host or a WordPress setting turns background updates off. Enable the override below to allow GitHub releases; WordPress’s other update requirements still apply.', 'seoprostack');
        if ($sources) {
            /* translators: %s: constant and registered filter callback names. */
            $message .= ' ' . sprintf(__('Background-update controls: %s.', 'seoprostack'), implode(', ', $sources));
        }
        return $message;
    }

    /** @return string[] Registered controls, not individual attribution of a block. */
    private static function host_controls() {
        $sources = array();
        if (defined('AUTOMATIC_UPDATER_DISABLED') && AUTOMATIC_UPDATER_DISABLED) {
            $sources[] = 'AUTOMATIC_UPDATER_DISABLED';
        }
        global $wp_filter;
        foreach (array('automatic_updater_disabled', 'plugins_auto_update_enabled') as $hook) {
            if (!isset($wp_filter[$hook])) {
                continue;
            }
            foreach ($wp_filter[$hook]->callbacks as $callbacks) {
                foreach ($callbacks as $entry) {
                    $sources[] = self::control_name($entry['function']);
                }
            }
        }
        return array_values(array_unique(array_filter($sources)));
    }

    /**
     * Names only: never show file paths or callback arguments.
     *
     * @param callable $callback Registered callback.
     * @return string Empty for our own override.
     */
    private static function control_name($callback) {
        if (!is_array($callback)) {
            return is_string($callback) ? $callback : __('Anonymous callback', 'seoprostack');
        }
        $class = is_object($callback[0]) ? get_class($callback[0]) : $callback[0];
        return __CLASS__ === $class ? '' : $class . '::' . $callback[1];
    }

    /**
     * @param string $key Setting key.
     */
    public static function panel($key) {
        // Panels belong to top-level cards; AUTO is a child of KEY.
        if (self::KEY !== $key) {
            return;
        }
        $notice = self::host_notice();
        if ('' !== $notice) {
            echo '<div class="sps-panel-note sps-panel-note--warning"><p>' . esc_html($notice) . '</p></div>';
        }
    }

    /**
     * @param array $tests Site Health tests.
     * @return array
     */
    public static function tests($tests) {
        $tests['direct']['seoprostack-github-auto-updates'] = array(
            'label' => __('GitHub background updates', 'seoprostack'),
            'test'  => array(__CLASS__, 'test'),
        );
        return $tests;
    }

    /** @return array */
    public static function test() {
        $notice = self::host_notice();
        $blocked = '' !== $notice;
        $message = $notice ?: __('WordPress allows background updates. GitHub updates still follow WordPress’s update requirements and any update holds.', 'seoprostack');
        if (SEOProStack_Settings::get(self::KEEP) && SEOProStack_Settings::get(self::KEEP_TOGGLED)) {
            $message .= ' ' . __('The host override is on for GitHub plugins and every plugin and theme with auto-updates on. Core and translations keep the host’s choice; update holds still apply.', 'seoprostack');
        } elseif (SEOProStack_Settings::get(self::KEEP)) {
            $message .= ' ' . __('The GitHub-only host override is on. Core and non-GitHub plugins and themes are excluded; update holds still apply.', 'seoprostack');
        }
        return array(
            'label'       => $blocked ? __('GitHub background updates are blocked', 'seoprostack') : __('GitHub background updates are allowed', 'seoprostack'),
            'status'      => $blocked ? 'recommended' : 'good',
            'badge'       => array('label' => __('Security', 'seoprostack'), 'color' => 'blue'),
            'description' => '<p>' . esc_html($message) . '</p>',
            'actions'     => '',
            'test'        => 'seoprostack-github-auto-updates',
        );
    }

    /**
     * Token from before the updater was shared: SEOPROSTACK_GITHUB_TOKEN and
     * the `seoprostack_github_token` filter.
     *
     * @param mixed  $token Token so far (WPALLSTARS_GITHUB_TOKEN or '').
     * @param string $repo  owner/repo.
     * @return string
     */
    public static function token($token, $repo) {
        $token = trim((string) $token);
        if ('' === $token && defined('SEOPROSTACK_GITHUB_TOKEN')) {
            $token = trim((string) SEOPROSTACK_GITHUB_TOKEN);
        }
        /**
         * Filter the GitHub token used for a repository. Kept for sites that
         * use it; new code can use `wpallstars_github_token`.
         *
         * @param string $token Token.
         * @param string $repo  owner/repo.
         */
        return (string) apply_filters('seoprostack_github_token', $token, $repo);
    }

    /**
     * Plugins filter from before the updater was shared.
     *
     * @param mixed $plugins Plugin file => array(repo, asset_only, version, name).
     * @return array
     */
    public static function plugins($plugins) {
        /**
         * Filter the plugins updated from GitHub releases. Kept for sites
         * that use it; new code can use `wpallstars_github_plugins`.
         *
         * @param array $plugins Plugin file => array(repo, asset_only, version, name).
         */
        return (array) apply_filters('seoprostack_github_plugins', (array) $plugins);
    }

    /**
     * Git Updater: update this plugin from GitHub even once it is on
     * WordPress.org.
     *
     * @param mixed $plugins Plugin files.
     * @return array
     */
    public static function git_updater_override($plugins) {
        $plugins   = (array) $plugins;
        $plugins[] = plugin_basename(SEOPROSTACK_FILE);
        return array_values(array_unique($plugins));
    }

    /**
     * Git Updater's cache of GitHub errors for this plugin (the site option
     * its get_cache_key() makes from our folder and "_error").
     *
     * @return string
     */
    private static function error_cache_key() {
        return 'ghu-' . md5(dirname(plugin_basename(SEOPROSTACK_FILE)) . '_error'); // NOSONAR: a cache or lock key, not security.
    }

    /**
     * When GitHub answers with an error (rate limit, or Not Found while the
     * repository is private), Git Updater caches it for 5 or 60 minutes so
     * it stops asking. Git Updater 14.4.2 keeps the first expiry time when it
     * caches the next error, so after one expiry every page load asked GitHub
     * again (and logged "Git Updater Error"). Give a new error its own expiry,
     * as Git Updater's develop branch does. Only this plugin's error cache.
     *
     * @param mixed $value Cache Git Updater is saving.
     * @return mixed
     */
    public static function renew_error_cache($value) {
        if (is_array($value) && isset($value['error_cache']['timeout'], $value['timeout'])
            && (int) $value['timeout'] <= time()) {
            $value['timeout'] = time() + max(1, (int) $value['error_cache']['timeout']) * MINUTE_IN_SECONDS;
        }
        return $value;
    }
}
