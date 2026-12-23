<?php
/**
 * What makes this plugin SEO Pro Stack: its features, settings tabs,
 * links, settings history and the helpers only it needs.
 *
 * The other files in includes/ and admin/ that the starter plugin also has
 * (the feature registry, settings store, base feature and admin screen)
 * read this class and differ from the starter's only in names. Keep
 * anything that only SEO Pro Stack needs here, in features or in its own
 * files loaded from here.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): ATTRIBUTION.txt (the starter's parts), SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 * @since 0.11.0
 */

if (!defined('ABSPATH')) {
    exit;
}

final class SEOProStack_Setup {

    /**
     * Built-in features, in the order their cards appear within each tab.
     * Each lives in includes/features/class-{lowercase-hyphenated-name}.php.
     */
    const FEATURES = array(
        'SEOProStack_Admin_Page_Fade',
        'SEOProStack_Admin_Access',
        'SEOProStack_Editor_Access',
        'SEOProStack_Security_Headers',
        'SEOProStack_Email_Protection',
        'SEOProStack_Https_Check',
        'SEOProStack_Min_Pass',
        'SEOProStack_Hardening',
        'SEOProStack_Vulnerability_Report',
        'SEOProStack_Vulnerability_Feed',
        'SEOProStack_Integrity_Checks',
        'SEOProStack_Developers',
        'SEOProStack_Admin_Menu',
        'SEOProStack_Widget_Control',
        'SEOProStack_Dashboard_Layout',
        'SEOProStack_Admin_Tidy',
        'SEOProStack_Update_Count',
        'SEOProStack_Woo_Tidy',
        'SEOProStack_Login_Screen',
        'SEOProStack_Notification_Emails',
        'SEOProStack_Admin_Notices',
        'SEOProStack_Freemius_Quiet',
        'SEOProStack_Appsero_Quiet',
        'SEOProStack_Imagify_Quiet',
        'SEOProStack_Admin_Bar_More',
        'SEOProStack_Admin_Bar_Hide',
        'SEOProStack_List_Columns',
        'SEOProStack_Avatar_Privacy',
        'SEOProStack_Author_Fields',
        'SEOProStack_Magic_Login',
        'SEOProStack_Duplicate_Posts',
        'SEOProStack_Post_Versions',
        'SEOProStack_Revisions',
        'SEOProStack_Preview_Links',
        'SEOProStack_Sticky_Posts',
        'SEOProStack_Bulk_Select_All',
        'SEOProStack_Post_Type_Switch',
        'SEOProStack_Hand_Order',
        'SEOProStack_Term_Tools',
        'SEOProStack_Menu_Visibility',
        'SEOProStack_Restrict_Content',
        'SEOProStack_Field_Search',
        'SEOProStack_Field_Content',
        'SEOProStack_Editor_Tidy',
        'SEOProStack_Editor_Dev_Tab',
        'SEOProStack_Translatepress_Colours',
        'SEOProStack_Language_Switcher',
        'SEOProStack_Hreflang_Country',
        'SEOProStack_Readabler_Colours',
        'SEOProStack_Wpgb_Colours',
        'SEOProStack_Fluentforms_Colours',
        'SEOProStack_Fluentcart_Kadence',
        'SEOProStack_Form_Keys',
        'SEOProStack_Kadence_Colour_Check',
        'SEOProStack_Kadence_Switch_Palette',
        'SEOProStack_Auto_Upload',
        'SEOProStack_Paste_Media',
        'SEOProStack_Svg_Uploads',
        'SEOProStack_Resize_Uploads',
        'SEOProStack_Replace_Media',
        'SEOProStack_Nextgen_Images',
        'SEOProStack_Watermark_Images',
        'SEOProStack_Media_Storage',
        'SEOProStack_Dark_Image_Contrast',
        'SEOProStack_Post_Scheduler',
        'SEOProStack_Iframe_Block',
        'SEOProStack_Screenshots',
        'SEOProStack_Link_Card_Block',
        'SEOProStack_Wikipedia_Previews',
        'SEOProStack_Word_Import',
        'SEOProStack_Post_Reactions',
        'SEOProStack_Social_Sharing',
        'SEOProStack_Brand_Icons',
        'SEOProStack_Brand_Assets',
        'SEOProStack_Spectra_Blocks',
        'SEOProStack_Term_Displays',
        'SEOProStack_Kadence_Filters',
        'SEOProStack_Short_Links',
        'SEOProStack_Remove_Cpt_Base',
        'SEOProStack_Gone_Urls',
        'SEOProStack_Robots_Txt',
        'SEOProStack_Old_Slugs',
        'SEOProStack_Rank_Math_Defaults',
        'SEOProStack_External_Links',
        'SEOProStack_Modal_Links',
        'SEOProStack_Status_Link',
        'SEOProStack_Redirect_Links',
        'SEOProStack_Linking',
        'SEOProStack_Maintenance',
        'SEOProStack_Speed_Plan',
        'SEOProStack_Preload_Pages',
        'SEOProStack_Keep_Pages_Cached',
        // After Keep pages cached: reads its purge scope and page cache.
        'SEOProStack_Cloudflare_Purge',
        'SEOProStack_Host_Redirect',
        'SEOProStack_Used_Css',
        // After Used CSS: its page buffer starts later, so it rewrites only the page's own styles.
        'SEOProStack_Font_Fallbacks',
        'SEOProStack_Delay_Scripts',
        // After Delay scripts: its page buffer starts later, so it checks WordPress's own tags first.
        'SEOProStack_Jquery_Footer',
        'SEOProStack_Fluentforms_Turnstile',
        'SEOProStack_Fluentforms_Later',
        'SEOProStack_Turnstile_Later',
        'SEOProStack_Ai_Engine_Later',
        'SEOProStack_Translatepress_Defer',
        'SEOProStack_Kadence_Scrollbar',
        'SEOProStack_Maps_Later',
        'SEOProStack_Delayed_Analytics',
        'SEOProStack_Image_Loading',
        'SEOProStack_Wp_Extras',
        'SEOProStack_Heartbeat',
        'SEOProStack_Quick_404',
        'SEOProStack_Deferred_Counts',
        'SEOProStack_Admin_Counts',
        'SEOProStack_Found_Rows',
        'SEOProStack_Database_Cleanup',
        'SEOProStack_Autoload_Options',
        'SEOProStack_Woo_Light',
        'SEOProStack_Account',
        'SEOProStack_Tutor_Light',
        'SEOProStack_Kadence_Library',
        'SEOProStack_Kadence_Icon_Picker',
        'SEOProStack_Rank_Math_Stats_Bar',
        'SEOProStack_Plugin_Loading',
        'SEOProStack_Plugin_Toggle',
        'SEOProStack_Plugin_Sizes',
        'SEOProStack_Plugin_Presets',
        'SEOProStack_Site_Templates',
        'SEOProStack_Database_Keys',
        'SEOProStack_Added_Keys',
        'SEOProStack_Fast_Keys',
        'SEOProStack_Database_Charset',
        'SEOProStack_Licence_Calls',
        'SEOProStack_Helpdesk_Imap',
        'SEOProStack_Plugin_Fixes',
        // After Plugin fixes, so its last pre_http_request filter counts their answers as not sent.
        'SEOProStack_Outbound_Calls',
        'SEOProStack_Hosting_Needs',
        // Sizes its ceilings from Hosting needs' peaks; set from init() below, before features boot.
        'SEOProStack_Memory_Ceilings',
        'SEOProStack_Db_Connections',
        'SEOProStack_Snippets_Audit',
        'SEOProStack_Plugin_References',
        'SEOProStack_Agency_Orders',
        'SEOProStack_Agency_Dashboard',
    );

    /**
     * Features that some builds leave out, loaded only when their file is
     * present. The WordPress.org build drops GitHub updates: plugins hosted
     * there may not install or update code from anywhere else. It also drops
     * the update hold, which alters WordPress update routines.
     */
    const OPTIONAL_FEATURES = array(
        'SEOProStack_Github_Updates',
        'SEOProStack_Update_Delay',
    );

    /**
     * Settings version. SEOProStack_Settings::maybe_migrate() runs
     * migrate() below and every feature's migrate() once per version.
     *
     * v1: copy pre-0.3.0 individual `wp_allstars_*` options into the array.
     * v2: the plugin was renamed from "WP Allstars" to "SEO Pro Stack"; copy the
     *     development `wp_allstars_options` array into `seoprostack_options`.
     * v3: features import settings from the plugins they replace
     *     (SEOProStack_Feature::migrate()).
     * v4: re-run feature imports for development builds at v3, after
     *     notification, duplicate and later replacement features were added.
     * v5: import The Paste settings (Paste into the Media Library) and
     *     Avatar Privacy's switch and profile pictures (Avatars without
     *     Gravatar), after 0.3.1 shipped at v4. Also Safe SVG (SVG uploads),
     *     Imsanity (Resize large uploads) and Enable Media Replace (Replace
     *     media files), CompressX (WebP and AVIF images; its resize limit
     *     goes to Resize large uploads), Easy Watermark's image
     *     watermark (Watermark pictures), Remove CPT base's post types
     *     (Short addresses for custom post types), Pretty Links' defaults
     *     for new links (Short links; its links are imported separately)
     *     and Browser Shots' switch (Website screenshots; it has no settings).
     *     Spectra block replacements switch on while Spectra is active and
     *     its blocks are in use.
     * v6: import Disable Bloat's switches, while it is active, after 0.7.0
     *     shipped at v5 (SEOProStack_Disable_Bloat): Tidy WooCommerce admin,
     *     Lighter WooCommerce pages, Remove WordPress extras, Tidy the login
     *     screen, Tidy admin screens and Simpler block editor, plus its
     *     W logo (Hide admin bar items), widgets and Dashboard boxes
     *     (Dashboard and sidebar widgets), Heartbeat (Fewer Heartbeat
     *     requests) and post revisions (Limit post revisions).
     * v7: import Hostinger Tools' and Disable Bloat's XML-RPC and application
     *     password switches (Turn off unused remote access) and Hostinger
     *     Tools' maintenance mode switch (Maintenance mode), leaving stored
     *     SEO Pro Stack choices and the other plugins' settings untouched.
     * v8: after 0.8.1 shipped at v7: switch on Menu item visibility where
     *     Nav Menu Roles has rules (its rules are read in place), Change
     *     post type and Term tools while Post Type Switcher and Term
     *     Management Tools are active, and import Simple Custom Post
     *     Order's post types, taxonomies and term order (Order by hand).
     * v9: switch on Old post addresses and Search custom fields while
     *     Slugs Manager and ACF: Better Search are active.
     * v10: switch on Link cards and Wikipedia previews while Bookmark Card
     *     and Wikipedia Preview are active.
     * v11: switch on Word documents in the editor while Mammoth .docx
     *     converter is active.
     * v12: switch on Like, save and share while Favorites is active, with
     *     the post types Favorites adds its button to.
     * v13: switch on Brand icons while Popular Brand Icons – Simple Icons is
     *     active.
     * v14: nothing since 0.10.1. In 0.10.0 it imported Lasso Lite's
     *     nofollow and sponsored defaults for new short links and switched
     *     Short links on while Lasso Lite was active with links; both only
     *     filled unset keys and are harmless now that the two run side by
     *     side, so they are left as they are. Short links no longer replaces
     *     Lasso Lite, which does more than links.
     * v15: import WP-Optimize's scheduled cleanup choices (Clean the
     *     database weekly), switched on only where LiteSpeed Cache runs on a
     *     LiteSpeed server.
     * v16: switch on Restrict content while Content Control is active, with
     *     its default message.
     * v17: import Widget Disable's Network Admin dashboard choices into the
     *     main site's hidden dashboard widgets on multisite.
     * v18: preserve saved admin plugin selections as always-load bypasses.
     * v19: Load plugins only where needed: clear the bypasses v18 and the
     *      site's first learn added for empty lists, and switch page
     *      learning on where the feature is off.
     * v20: switch on Tag clouds and related posts while TaxoPress or Tag
     *      Groups is active with displays, groups or taxonomies, with the
     *      post types TaxoPress adds related posts to.
     * v21: import Flying Images' lazy loading exclusions (Image loading),
     *      switched on where its lazy loading is on.
     * v22: Organise the admin menu's client safeguards and developer list
     *      move to Developer admins: switched on where the menu was
     *      organised with safeguards on, limited to code changes and
     *      administrators as before, with the same developers.
     * v23: Load plugins only where needed: switch on "Also skip them for
     *      people who are logged in" on sites installed before it became
     *      the default (owner's choice, #426).
     * v24: Readable list columns: remove Readabler's column where Columns
     *      to remove was stored before it was offered (#575).
     * v25: import Auto Upload Images' settings (Copy linked images to Media
     *      Library), switched on while it is active (#613).
     * v26: Modern admin colours is removed; everyone's saved admin colour
     *      scheme applies again. Where it was on before WordPress 7.0,
     *      people who never picked a scheme keep Modern
     *      (retire_admin_colors(), #678).
     * v27: import Really Simple Security's switches while it is active (its
     *      network option when network-active): HTTPS and security headers
     *      (with Hostinger Tools' "Redirect to HTTPS"), and, where those
     *      settings are not stored yet, its hardening into Turn off unused
     *      remote access, Tidy the login screen, Tidy admin screens and
     *      Remove WordPress extras (#698).
     * v28: Editors use the business plugins: add Fluent Forms where 1.3.70's
     *      whole plugin list is stored (#905).
     * v29: Simpler block editor unpins other plugins' panels once for
     *      people who had them pinned (#919).
     * v30: the same, once, for Hreflang Manager (the full plugin's panel,
     *      missed in v29), and Kadence Simple Share's settings are imported
     *      into Social sharing (#921).
     * v31: Social sharing takes Kadence Simple Share's network order where
     *      v30 imported its networks in Social sharing's order (#923).
     * v32: Social sharing adds Copy page link after the stored networks (#931).
     * v33: where Social sharing is off, its networks, post types, style and
     *      size still at 1.3.82's defaults take the new ones (#938).
     * v34: where Avatars without Gravatar is on, Settings → Discussion →
     *      Show Avatars is turned on once, and the first Gravatar copies are
     *      scheduled (#945).
     * v35: Simpler block editor's Advanced Text for new lines is switched
     *      off once, so core's Paragraph, with its typing shortcuts ("* "
     *      for a list), is what typing makes again (#978).
     * v36: My Account without WooCommerce takes WooCommerce's "Allow
     *      customers to create an account on the My account page" as its
     *      People can sign up, where WooCommerce stored it (#1644).
     */
    const DB_VERSION = 36;

    /**
     * Tab slugs renamed in 0.4.0, old => new. Settings that still use an
     * old slug (for example from the schema filter) land on the new tab,
     * and old admin links open the new tab.
     */
    const RENAMED_TABS = array(
        'general'  => 'admin',
        'workflow' => 'content',
        'advanced' => 'links',
    );

    /**
     * Each site's own tables, without the site's table prefix: the link
     * index's three (SEOProStack_Link_Index) and the media storage's claim,
     * URL and kept-original indexes. uninstall.php drops the same tables.
     *
     * @var string[]
     */
    const SITE_TABLES = array(
        'seoprostack_links',
        'seoprostack_link_health',
        'seoprostack_link_clicks',
        'seoprostack_media_claims',
        'seoprostack_media_urls',
        'seoprostack_media_originals',
    );

    /**
     * Links in the settings screen header; leave one out for no button.
     *
     * - source:  the plugin's code (its GitHub repository)
     * - support: where people report problems (the plugin's GitHub issues)
     * - donate:  where people can support the maker
     *
     * @return array<string,string>
     */
    public static function header_links() {
        return array(
            'source'  => 'https://github.com/wpallstars/seoprostack',
            'support' => 'https://github.com/wpallstars/seoprostack/issues',
            'donate'  => 'https://buymeacoffee.com/marcusquinn',
        );
    }

    /**
     * Load SEO Pro Stack's own helpers, before the features.
     */
    public static function load() {
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-admin-bar.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-disable-bloat.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-litespeed.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-wp-optimize.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-page-cache.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-term-list.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-term-legacy.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-fluentcrm-email-dark.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-fluentcrm-email-dark-marker.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-kadence-slider-markup.php';
        if (is_multisite()) {
            require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-network-plugins.php';
        }
        // Usually loaded already by the must-use file of "Load plugins only
        // where needed"; features ask it which plugins are active.
        if (!class_exists('SEOProStack_Plugin_Loader', false)) {
            require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-plugin-loader.php';
        }
        // Also loaded by that must-use file, before other plugins.
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-option-writes.php';
        // Memory ceilings' sizes, WP-CLI and cron peaks, and its Hosting needs rows.
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-memory-sizes.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-memory-peaks.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-memory-trim.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-memory-needs.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-memory-report.php';
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-memory-warning.php';
    }

    /**
     * Register the helpers' hooks, after the settings store's.
     */
    public static function init() {
        // Deleting a network site drops its tables: ours too, whichever
        // features are on, as a site keeps a table after its feature is off.
        add_filter('wpmu_drop_tables', array(__CLASS__, 'site_tables'), 10, 2);

        // A memory limit for this process as soon as SEO Pro Stack loads, so a
        // WP-CLI command never runs without one (Memory ceilings).
        SEOProStack_Memory_Ceilings::early();

        if (defined('WP_CLI') && WP_CLI) {
            require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-health-cli.php';
            WP_CLI::add_command('seoprostack health', 'SEOProStack_Health_CLI');
            if (SEOProStack_Health_CLI::auditing()) {
                SEOProStack_Health_CLI::prepare();
                return;
            }
        }
        SEOProStack_Admin_Bar::init();
        SEOProStack_Disable_Bloat::init();
        SEOProStack_Litespeed::init();
        SEOProStack_WP_Optimize::init();
        SEOProStack_Page_Cache::init();
        SEOProStack_FluentCRM_Email_Dark::init();
        if (class_exists('SEOProStack_Network_Plugins', false)) {
            SEOProStack_Network_Plugins::init();
        }

        // Kadence slides as div, so the roles Splide gives them are valid
        // (GH#1528); on with Plugin fixes, checked when a block is drawn.
        SEOProStack_Kadence_Slider_Markup::boot();

        // Fixes that cannot wait for the features' boot on init.
        SEOProStack_Plugin_Fixes::early();
        SEOProStack_Editor_Access::early();

        // "Load plugins only where needed" may skip plugins on a request;
        // they still count as active, and saved choices that belong to them
        // stay listed.
        add_filter('seoprostack_stored_active_plugins', array('SEOProStack_Plugin_Loader', 'stored_active_plugins'));
        add_filter('seoprostack_plugins_skipped', array('SEOProStack_Plugin_Loader', 'is_filtered'));

        // On every request, so deactivating from WP-CLI also removes them.
        register_deactivation_hook(SEOPROSTACK_FILE, array(__CLASS__, 'remove_dark_copies'));

        // Our blocks' scripts and styles carry the plugin's version, so a
        // release that changes one reaches browsers and caches (GH#1666).
        add_filter('block_type_metadata', array(__CLASS__, 'block_version'));

        if (is_admin()) {
            self::prime_admin_options();
        }
    }

    /**
     * Give SEO Pro Stack's blocks the plugin's version (block_type_metadata).
     * WordPress adds it to the address of each block's scripts and styles,
     * which browsers and Cloudflare keep for a year, so a changed file needs
     * a new version. The blocks' *.asset.php files list only dependencies,
     * so their scripts take this version too; version in block.json is not
     * used.
     *
     * @param mixed $metadata Block metadata from block.json, with its file.
     * @return mixed
     */
    public static function block_version($metadata) {
        if (!is_array($metadata) || empty($metadata['file']) || !is_string($metadata['file'])) {
            return $metadata;
        }
        static $blocks = null;
        if (null === $blocks) {
            $real   = realpath(SEOPROSTACK_DIR . 'blocks');
            $blocks = $real ? trailingslashit(wp_normalize_path($real)) : '';
        }
        if ('' !== $blocks && 0 === strpos(wp_normalize_path($metadata['file']), $blocks)) {
            $metadata['version'] = SEOPROSTACK_VERSION;
        }
        return $metadata;
    }

    /**
     * A deleted network site's tables, with ours added (wpmu_drop_tables):
     * WordPress drops each with DROP TABLE IF EXISTS, so a table the site
     * never made is no harm.
     *
     * @param mixed $tables  Table names.
     * @param mixed $site_id Site being deleted.
     * @return array
     */
    public static function site_tables($tables, $site_id = 0) {
        global $wpdb;
        $tables = (array) $tables;
        $prefix = $wpdb->get_blog_prefix((int) $site_id ?: get_current_blog_id());
        foreach (self::SITE_TABLES as $name) {
            if (!in_array($prefix . $name, $tables, true)) {
                $tables[$name] = $prefix . $name;
            }
        }
        return $tables;
    }

    /**
     * Plugin deactivated: remove the dark copies of other plugins'
     * stylesheets (uninstall does the same for every site).
     */
    public static function remove_dark_copies() {
        require_once SEOPROSTACK_DIR . 'includes/admin/class-seoprostack-dark-fallback.php';
        SEOProStack_Dark_Fallback::remove();
    }

    /**
     * Small options that are not autoloaded but that every admin screen
     * reads, mostly to tidy up after a feature switched off (and so missing
     * on most sites): one query for all, instead of one each. Options that
     * can grow (the admin menu cache, the plugin map, licence call records)
     * are left out. WordPress 6.4 and newer.
     */
    private static function prime_admin_options() {
        if (!function_exists('wp_prime_option_caches')) {
            return;
        }
        wp_prime_option_caches(array(
            'seoprostack_autoload_changes',            // SEOProStack_Autoload_Options::CHANGES
            'seoprostack_litespeed_server',            // SEOProStack_Litespeed::OPTION
            'seoprostack_hardening_files',             // SEOProStack_Hardening::FILES_STATE (single site)
            'seoprostack_script_probes',               // SEOProStack_Hardening::TRAFFIC_STATE (single site)
            'seoprostack_nextgen_synced',              // SEOProStack_Nextgen_Images::SYNCED
            'seoprostack_noabort_rules',               // SEOProStack_Plugin_Fixes::NOABORT_SYNCED (single site)
            'seoprostack_restrict_imported',           // SEOProStack_Restrict_Content::IMPORT_OPTION
            'seoprostack_short_links_presets',         // SEOProStack_Short_Links::PRESETS_OPTION
            'seoprostack_database_cleanup_cron_seen',  // SEOProStack_Database_Cleanup::CRON_SEEN
            'seoprostack_link_tables',                 // SEOProStack_Link_Index::VERSION
            'seoprostack_link_index',                  // SEOProStack_Link_Index::STATE
            'seoprostack_storage_error',              // SEOProStack_Media_Storage::ERROR
        ));
    }

    /**
     * Imports that belong to no feature, run once per DB_VERSION before
     * the features' own: settings from the plugin's earlier names.
     *
     * Old options are left in place so a downgrade keeps working;
     * uninstall.php removes ours. Other plugins' options are never touched.
     *
     * @param array $options      Stored settings (raw, without defaults).
     * @param int   $from_version Stored settings version before this upgrade.
     * @return array
     */
    public static function migrate(array $options, $from_version) {
        $renamed = get_option('wp_allstars_options', array());
        if (is_array($renamed)) {
            $options += $renamed;
        }

        $options = self::retire_admin_colors($options, $from_version);

        $legacy_map = array(
            'wp_allstars_auto_upload_images' => 'auto_upload_images',
            'wp_allstars_max_width'          => 'auto_upload_max_width',
            'wp_allstars_max_height'         => 'auto_upload_max_height',
            'wp_allstars_exclude_urls'       => 'auto_upload_exclude_domains',
            'wp_allstars_image_name_pattern' => 'auto_upload_filename_pattern',
            'wp_allstars_image_alt_pattern'  => 'auto_upload_alt_pattern',
        );

        $schema = SEOProStack_Settings::schema();
        foreach ($legacy_map as $legacy => $key) {
            $legacy_value = get_option($legacy, null);
            if (null !== $legacy_value && '' !== $legacy_value && !array_key_exists($key, $options) && isset($schema[$key])) {
                $options[$key] = SEOProStack_Settings::sanitize_value($legacy_value, $schema[$key]);
            }
        }

        return $options;
    }

    /**
     * Modern admin colours is removed (#678). It only showed the "Modern"
     * scheme in place of each person's saved one, so everyone's own choice
     * applies again. Before WordPress 7.0, people who never picked a scheme
     * would see core's "Fresh" instead of the Modern they saw while it was
     * on: save Modern for them, once (keep_modern_scheme()). From 7.0 Modern
     * is core's default and core's own upgrade moved saved Fresh to Modern,
     * so nothing is written there. Other schemes are never changed.
     *
     * @param array $options      Stored settings (raw, without defaults).
     * @param int   $from_version Stored settings version before this upgrade.
     * @return array Settings without the removed key.
     */
    private static function retire_admin_colors(array $options, $from_version) {
        global $wpdb;

        $key = 'modern_admin_colors';
        if ((int) $from_version >= 26) {
            return $options;
        }
        if (array_key_exists($key, $options)) {
            $was_on = !empty($options[$key]);
        } else {
            // Pre-0.3.0 sites, before the settings were one option.
            $legacy = get_option('wp_allstars_admin_color_scheme', '');
            $was_on = null !== $legacy && '' !== $legacy && SEOProStack_Settings::sanitize_value($legacy, array('type' => 'bool'));
        }
        unset($options[$key]);

        // People who picked their own scheme while it was on.
        $own_choice = $wpdb->get_blog_prefix() . 'seoprostack_own_admin_color';
        if ($was_on && version_compare(get_bloginfo('version'), '7.0-alpha', '<')) {
            self::keep_modern_scheme($own_choice);
        }
        delete_metadata('user', 0, $own_choice, '', true);

        return $options;
    }

    /**
     * Save the "Modern" admin colour scheme for this site's users who never
     * picked one: none saved, or "Fresh", which WordPress before 7.0 saves
     * for every new user (wp_insert_user()) and 7.0's upgrade treats the
     * same way. Not for people who picked their own scheme while Modern
     * admin colours was on. One query finds them, then two per 500 users.
     *
     * @param string $own_choice User meta key marking an own choice.
     */
    private static function keep_modern_scheme($own_choice) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off step in the settings upgrade.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.user_id, MAX(s.umeta_id) AS saved FROM {$wpdb->usermeta} c"
            . " LEFT JOIN {$wpdb->usermeta} s ON s.user_id = c.user_id AND s.meta_key = %s"
            . " LEFT JOIN {$wpdb->usermeta} o ON o.user_id = c.user_id AND o.meta_key = %s"
            . " WHERE c.meta_key = %s AND o.umeta_id IS NULL AND (s.umeta_id IS NULL OR s.meta_value IN (%s, %s))"
            . ' GROUP BY c.user_id',
            'admin_color',
            $own_choice,
            $wpdb->get_blog_prefix() . 'capabilities',
            'fresh',
            ''
        ));

        foreach (array_chunk((array) $rows, 500) as $chunk) {
            $saved   = array();
            $missing = array();
            foreach ($chunk as $row) {
                if ($row->saved) {
                    $saved[] = (int) $row->user_id;
                } else {
                    $missing[] = (int) $row->user_id;
                }
            }
            if ($saved) {
                $in = implode(',', array_fill(0, count($saved), '%d'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one-off step in the settings upgrade; placeholders built above, values passed as one array.
                $wpdb->query($wpdb->prepare("UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE meta_key = %s AND meta_value IN (%s, %s) AND user_id IN ($in)", array_merge(array('modern', 'admin_color', 'fresh', ''), $saved)));
            }
            if ($missing) {
                $values = implode(',', array_fill(0, count($missing), '(%d, %s, %s)'));
                $args   = array();
                foreach ($missing as $user_id) {
                    array_push($args, $user_id, 'admin_color', 'modern');
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one-off step in the settings upgrade; placeholders built above.
                $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) VALUES $values", $args));
            }
            foreach (array_merge($saved, $missing) as $user_id) {
                wp_cache_delete($user_id, 'user_meta');
            }
        }
    }

    /**
     * Settings tabs, in navigation order. A tab shows only when a setting
     * uses it.
     *
     * @return array<string,array{label:string,description:string}>
     */
    public static function settings_tabs() {
        return array(
            'admin' => array(
                'label'       => __('Admin', 'seoprostack'),
                'description' => __('The dashboard, admin bar, logins and emails.', 'seoprostack'),
            ),
            'security' => array(
                'label'       => __('Security', 'seoprostack'),
                'description' => __('HTTPS, passwords, remote access and known vulnerabilities. Two-step login and login limits are FluentAuth’s.', 'seoprostack'),
            ),
            'content' => array(
                'label'       => __('Content', 'seoprostack'),
                'description' => __('Writing, editing and publishing posts.', 'seoprostack'),
            ),
            'media' => array(
                'label'       => __('Media', 'seoprostack'),
                'description' => __('Images and other uploads.', 'seoprostack'),
            ),
            'links' => array(
                'label'       => __('Links', 'seoprostack'),
                'description' => __('Redirects, removed pages and short links.', 'seoprostack'),
            ),
            'speed' => array(
                'label'       => __('Speed', 'seoprostack'),
                'description' => __('Loading pages faster, for visitors and in the editor.', 'seoprostack'),
            ),
            'server' => array(
                'label'       => __('Server', 'seoprostack'),
                'description' => __('The database, server load, PHP memory and calls to other sites.', 'seoprostack'),
            ),
            'plugins' => array(
                'label'       => __('Plugins', 'seoprostack'),
                'description' => __('The Plugins screen and plugin settings.', 'seoprostack'),
            ),
            'agency' => array(
                'label'       => __('Agency', 'seoprostack'),
                'description' => __('Selling services and apps: orders, client updates and a client dashboard, with Fluent Forms, Fluent Boards, Fluent Support and friends.', 'seoprostack'),
            ),
            'maintenance' => array(
                'label'       => __('Maintenance', 'seoprostack'),
                'description' => __('Updates, repairs and housekeeping.', 'seoprostack'),
            ),
        );
    }

    /**
     * Admin requests: load and start the Discover tabs, the plugin
     * installer, the Agency examples and the Plugins screen notes on
     * plugins hosts add to new sites.
     */
    public static function admin() {
        $files = array(
            'admin/data/free-plugins.php',
            'admin/data/pro-plugins.php',
            'admin/data/hosting-providers.php',
            'admin/data/tools.php',
            'admin/includes/class-link-cards.php',
            'admin/includes/class-plugin-manager.php',
            'admin/includes/class-free-plugins-manager.php',
            'admin/includes/class-pro-plugins-manager.php',
            'admin/includes/class-hosting-manager.php',
            'admin/includes/class-tools-manager.php',
            'admin/includes/class-theme-manager.php',
            'admin/includes/class-agency-examples.php',
            'admin/includes/class-host-plugins.php',
            'admin/includes/class-core-plugins.php',
            'includes/admin/class-seoprostack-admin-whole-theme.php',
            'includes/admin/class-seoprostack-dark-fallback.php',
        );
        foreach ($files as $file) {
            require_once SEOPROSTACK_DIR . $file;
        }

        SEOProStack_Theme_Manager::init();
        SEOProStack_Plugin_Manager::init();
        SEOProStack_Agency_Examples::init();
        SEOProStack_Host_Plugins::init();
        SEOProStack_Core_Plugins::init();
        SEOProStack_Admin_Whole_Theme::init();
        SEOProStack_Dark_Fallback::init();

        // Priority 0, so other code filtering the tabs sees these as before.
        add_filter('seoprostack_admin_tabs', array(__CLASS__, 'discover_tabs'), 0);
        add_filter('seoprostack_admin_script_deps', array(__CLASS__, 'script_deps'), 0, 2);
        add_filter('seoprostack_admin_script_data', array(__CLASS__, 'script_data'), 0, 2);
        add_action('seoprostack_admin_enqueue', array(__CLASS__, 'enqueue_assets'));
    }

    /**
     * SEO Pro Stack's own admin styles and script, after the shared ones:
     * the discover tabs, the Agency tab's example data and the watermark
     * note.
     */
    public static function enqueue_assets() {
        $css = 'admin/css/seoprostack-tabs.css';
        $js  = 'admin/js/seoprostack-tabs.js';
        wp_enqueue_style('seoprostack-tabs', SEOPROSTACK_URL . $css, array('seoprostack-admin'), file_exists(SEOPROSTACK_DIR . $css) ? (string) filemtime(SEOPROSTACK_DIR . $css) : SEOPROSTACK_VERSION);
        wp_enqueue_script('seoprostack-tabs', SEOPROSTACK_URL . $js, array('seoprostack-admin'), file_exists(SEOPROSTACK_DIR . $js) ? (string) filemtime(SEOPROSTACK_DIR . $js) : SEOPROSTACK_VERSION, true);
        wp_set_script_translations('seoprostack-tabs', 'seoprostack');
        add_action('admin_head', array(__CLASS__, 'print_whole_screen'), PHP_INT_MAX);
    }

    /**
     * Draw SEO Pro Stack's screens whole. The browser otherwise draws a
     * screen as soon as it has read the admin menu, before the admin bar,
     * header, tabs and settings (about 700 KB of page), so changing tabs
     * showed the menu alone for a moment: header and tabs blinked out and
     * back. This asks it to wait until the page has been read up to the
     * footer (Chrome and Edge 124+; other browsers ignore it), keeping the
     * previous screen in view until then, as lighter screens such as SEO
     * Pro Stats' do anyway.
     *
     * Printed last in the head: Chrome forgets the request whenever HTML is
     * parsed into the page before the footer is read (jQuery does so as it
     * loads in the head), and then warns "Did not find element expected to
     * be parsed". Scripts that run while the page is read should parse HTML
     * with DOMParser instead, as the admin menu's flyouts do.
     */
    public static function print_whole_screen() {
        echo '<link rel="expect" href="#wpfooter" blocking="render" />' . "\n";
    }

    /**
     * Discover tabs: themes, plugins, hosting and tools, as one Recommended
     * tab with a second row (the core 'menu'). The directories of links are
     * also on the network screen (multisite); Theme and Free Plugins
     * activate for one site, so they stay on each site's screen.
     *
     * @param array $tabs Tabs keyed by slug.
     * @return array
     */
    public static function discover_tabs($tabs) {
        $menu = __('Recommended', 'seoprostack');
        return array_merge((array) $tabs, array(
            'theme' => array(
                'label'      => __('Theme', 'seoprostack'),
                'group'      => 'discover',
                'menu'       => $menu,
                'render'     => array('SEOProStack_Theme_Manager', 'display_tab_content'),
                'capability' => 'switch_themes',
            ),
            'recommended' => array(
                'label'      => __('Free Plugins', 'seoprostack'),
                'group'      => 'discover',
                'menu'       => $menu,
                'render'     => array('SEOProStack_Free_Plugins_Manager', 'display_tab_content'),
                // On multisite only super admins can install plugins.
                'capability' => 'install_plugins',
                // The whole screen: more cards per row, a wider list.
                'wide'       => true,
            ),
            'pro' => array(
                'label'   => __('Pro Plugins', 'seoprostack'),
                'group'   => 'discover',
                'menu'    => $menu,
                'render'  => array('SEOProStack_Pro_Plugins_Manager', 'display_tab_content'),
                'network' => true,
            ),
            'hosting' => array(
                'label'   => __('Hosting', 'seoprostack'),
                'group'   => 'discover',
                'menu'    => $menu,
                'render'  => array('SEOProStack_Hosting_Manager', 'display_tab_content'),
                'network' => true,
            ),
            'tools' => array(
                'label'   => __('Tools', 'seoprostack'),
                'group'   => 'discover',
                'menu'    => $menu,
                'render'  => array('SEOProStack_Tools_Manager', 'display_tab_content'),
                'network' => true,
            ),
        ));
    }

    /**
     * The Free Plugins and Theme tabs install and activate with core's own
     * scripts (as Plugins → Add New does).
     *
     * @param string[] $deps Script dependencies.
     * @param string   $tab  Active tab.
     * @return string[]
     */
    public static function script_deps($deps, $tab) {
        if (in_array($tab, array('recommended', 'theme'), true)) {
            wp_enqueue_script('plugin-install');
            wp_enqueue_script('updates');
            add_thickbox();
            $deps[] = 'updates';
        }
        return $deps;
    }

    /**
     * Data for the admin script: messages, and the plugin sizes request on
     * the Free Plugins tab.
     *
     * @param array  $data Script data.
     * @param string $tab  Active tab.
     * @return array
     */
    public static function script_data($data, $tab) {
        $data['i18n'] = array_merge(isset($data['i18n']) ? (array) $data['i18n'] : array(), array(
            'loadFailed' => __('Could not load this list. Please reload the page.', 'seoprostack'),
            'noMatches'  => __('No matches.', 'seoprostack'),
            'activated'  => __('Activated', 'seoprostack'),
        ));
        $data['sizes'] = 'recommended' === $tab && class_exists('SEOProStack_Plugin_Sizes') ? array(
            'action' => SEOProStack_Plugin_Sizes::AJAX,
            'nonce'  => wp_create_nonce(SEOProStack_Plugin_Sizes::AJAX),
        ) : null;
        return $data;
    }
}
