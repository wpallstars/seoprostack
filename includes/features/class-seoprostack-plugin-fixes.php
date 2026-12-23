<?php
/**
 * Fixes for other plugins.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * Works around bugs in other plugins that slow sites down, through those
 * plugins' own hooks. Nothing is stored and no other plugin's settings are
 * changed: switching this off brings each bug back as it was.
 *
 * Lasso Lite (Simple URLs) 159 saves the reply of lasso.link's
 * server-lite/getinfo, {"site_id": "…"}, as its site ID instead of the
 * 32-character ID inside it. Its own check then rejects the ID, so on every
 * admin request by an administrator (admin-ajax included) it asks lasso.link
 * again, which takes about 400 ms, and its one-time install report never
 * goes. Its `lasso_lite_estimate_earning_site_id` filter gets the ID from
 * the saved reply. Lasso Lite then sends its install report once and stops
 * asking; its other reports (each setup step once, a weekly earnings
 * estimate in the background) run as its makers intended.
 *
 * Tutor LMS Pro's updater (checked with 4.1.0) reads the version, download
 * address and tested WordPress version from any update reply with status
 * 200, even one whose details are empty, as the "no update" reply of the
 * copies sold by GPL resellers is: six PHP warnings and deprecation notices
 * on every update check, in the debug log and WP-CLI output. Such a reply,
 * from the server or from a filter on `pre_http_request`, is completed with
 * the installed version and no download address, so the updater sees no
 * update, as the reply meant. Status stays 200 (its licence check before
 * updating reads it), and replies that offer an update are left alone.
 * Tutor LMS Certificate Builder (checked with 1.3.2) ships the same updater
 * and registers as a free product, so every copy gets that empty reply
 * (four warnings per check, about version, download_url, tested_wp_version
 * and url); its reply is completed the same way.
 *
 * Freesoul Deactivate Plugins 2.6.9 and its PRO add-on (1.3.0.0, which
 * needs the free plugin) leave pieces behind when switched off. Deactivating
 * one left the other active, and PRO's own deactivation hook is registered
 * for a file that is not the plugin's, so it never runs. The free plugin
 * deletes its must-use file (mu-plugins/eos-deactivate-plugins.php) only on
 * single sites, and only when its own code runs during the deactivation; a
 * file left behind keeps skipping plugins by Freesoul's saved rules on single
 * sites and shows an error on every admin screen. Deactivating either one,
 * from any screen or WP-CLI, now deactivates both in the same place (this
 * site, or the network), and once neither is active anywhere the must-use
 * file is deleted, if it is Freesoul's. Activating the free plugin puts the
 * file back.
 *
 * Readabler 2.0.18 (and other Merkulove plugins built on the same "Unity"
 * code) asks its server for product information on every load of the
 * Plugins screen, waiting up to 60 seconds, even while it has the answer
 * cached for a day. When the request fails (a timeout, the server down, or
 * HTTP Requests Manager blocking it), it adds an admin notice that throws an
 * exception outside its own error handling, so the Plugins screen stops
 * with "There has been a critical error on this website". The request is
 * now skipped while its cached answer is there, and the throwing notice is
 * removed before it runs (Readabler already logs the failure itself).
 *
 * Readabler (checked with 2.0.20) gives the front end its reading mask
 * height as $options['reading_mask_height'] ?? 0. The height's default (100
 * px) is collected only when its Design tab lists the field, which it does
 * only when the settings it has at that moment have Reading Mask or the ADHD
 * Friendly profile on; on a site whose General tab was never saved they do
 * not, so the height was 0. A visitor who picked the ADHD Friendly profile
 * then got a mask over the whole window that took every click (menus, links
 * and buttons stopped working), and Readabler kept that choice for later
 * pages. While the Design tab's settings have no height, they now read
 * Readabler's own default; a saved height is left alone (#1590).
 *
 * Tutor LMS 4.1.0 names its foreign keys the same on every site
 * (fk_tutor_order_item_order_id and eight more), but MySQL and MariaDB need
 * each name once per database. On a network, or sites sharing a database,
 * only the first site gets its order, cart and coupon tables; on the others
 * Tutor's installer fails quietly, and its 3.8.0 upgrade then fails on every
 * admin screen ("Foreign key constraint is incorrectly formed") because
 * tutor_order_items is missing. Its cart and coupon tables also point at
 * {prefix}users, which subsites do not have. When Tutor creates a table, a
 * name another table already has gets the site's table prefix, and the
 * users table is the network's. On an admin screen of a site where Tutor is
 * installed but tutor_order_items is missing, Tutor's own installer is run
 * once (a failure waits a day before the next try).
 *
 * Tutor LMS Pro 4.0.9's updater deletes the update_plugins transient and runs
 * wp_update_plugins() on every load of the Plugins screen, so that screen
 * waits for every plugin's update and licence servers each time (seconds on
 * a site with many premium plugins). Its closure is removed, and WordPress's
 * own check on that screen, at most once an hour, stays.
 *
 * Comment Goblin 1.2.0 asks its server for update details on every read of
 * the update_plugins transient (many times on each admin screen), and keeps
 * the answer for a day only when the request succeeds. While its server
 * fails (as commentgoblin.com did, with a certificate for another name), each
 * read waits for that failure. After a failure, its update check is answered
 * at once with the "request failed" error it already handles, for 12 hours
 * (a site transient, so for every site of a network).
 *
 * Action Scheduler (in WooCommerce, Rank Math, FluentCRM and others) runs
 * queued actions in a request it starts itself and does not wait for, and
 * WordPress starts cron (wp-cron.php) the same way. A LiteSpeed server stops
 * PHP as soon as the caller hangs up, unless the request has sent output
 * already, so ignore_user_abort() does not help: the run stops partway,
 * Action Scheduler marks its actions failed after 300 seconds, and a query
 * stopped in the middle leaves "Commands out of sync" database errors for
 * every query at shutdown. A visitor leaving a page can interrupt its query
 * the same way. LiteSpeed's noabort variable keeps every request running
 * within PHP's and LiteSpeed's normal time limits, even after a disconnect.
 * Abandoned requests still use CPU; LiteSpeed Cache's page cache keeps that
 * cost small for cached anonymous pages. The rules go in a block at the top of
 * the site's .htaccess (before WordPress's rules, which end rule processing
 * for existing files on a network), on a network following the main site's
 * switch, and the block is removed when this is switched off or SEO Pro
 * Stack is deactivated. With Tutor LMS Pro's push worker (below), these are
 * the fixes that write a file.
 *
 * MainWP Child (checked with 6.2.1) prints the Branding extension's "Global
 * footer" text on every front-end page, at wp_footer after the theme's
 * footer and outside any element, so it shows unstyled below the site's
 * footer (as "Email support@… for assistance." did on agency sites). Its
 * branding_global_footer callback is removed on the front end; the same
 * text set as "Dashboard footer" still shows in the admin footer, and
 * MainWP's saved settings are left alone. Its Contact Support form puts the
 * client's address only in From, which a mail plugin sending from the site's
 * own address replaces; the email also gets it as Reply-To, so replies and
 * help-desk tickets reach the client.
 *
 * Kadence Pro 1.2.5 moved its libraries (PSR interfaces, StellarWP, DI52,
 * LiquidWeb Harbor) into vendor-prefixed/ under new names but kept the old
 * names in its Composer class map: 348 of its 354 entries point at files it
 * does not ship. Its autoloader goes first, so when another plugin that
 * ships one of those libraries itself (AI Engine Pro, Kadence Conversions
 * and others ship psr/container) asks for a class, PHP warns "Failed
 * opening" for the missing file before the right copy loads. As SEO Pro
 * Stack loads (or as Kadence Pro does, if later), the entries whose folder
 * is missing are dropped from Kadence Pro's class map, so the lookup goes
 * straight on to the plugin that has the class.
 *
 * WP Crontrol (checked with 1.21.2) shows "The DISABLE_WP_CRON constant is
 * set to true. WP-Cron spawning is disabled." on its Cron Events screen
 * whenever that constant is set, with no way to dismiss it, and does not
 * say whether the cron job on the server that should replace it runs. Its
 * notice now says that instead, by Site Health's measure when the constant
 * is set: fine while no event is more than 15 minutes late, a warning
 * naming a later event, and an error once one is more than an hour late.
 *
 * Hostinger's Monarx agent (the monarxprotect PHP extension) schedules
 * mnx_versions_cron_event every 10 minutes, on its own mnx_ten_minutes
 * schedule, but registers that schedule (and the task's code) only on web
 * requests. Where a cron job runs wp-cron.php or WP-CLI from the command
 * line, each due run fails to reschedule the task ("Cron reschedule event
 * error for hook: mnx_versions_cron_event, Error code: invalid_schedule",
 * thousands of lines a day in error_log), WordPress drops it, and the next
 * web visit schedules it again. On cron and WP-CLI requests, a missing
 * schedule of a host's task (Database cleanup's HOST_CRON prefixes) is
 * registered with the interval stored with the task, so it stays scheduled.
 * Its code is not there, so nothing runs, as before. Other tasks whose
 * schedule is missing are still dropped, as WordPress intends.
 *
 * WordPress's scheduled tasks list (the cron option) is written whole from
 * each request's copy, so a long request, such as a cron run, writes back
 * the list it read at the start over other requests' changes, and recurring
 * tasks pile up copies (AI Engine, Link Whisper, Freemius and MainWP Child:
 * 2 to 5 on most sites of one hosting account). SEOProStack_Cron_List
 * writes only what each request changed onto the stored list, and each cron
 * run removes extra copies of recurring tasks. AI Engine 3.9.0's
 * ensure_cron_scheduled() runs on every request and, when its every-minute
 * task runner is more than 5 minutes late, as it regularly is with a server
 * cron job every 5 minutes, removes it and schedules it a minute later:
 * from visitors' page loads, so the runner was rewritten instead of run.
 * mwai_runner() schedules it only when missing.
 *
 * Burst Statistics 3.7.2 moves browser, browser version, device and
 * platform names from {prefix}burst_statistics into lookup tables, which it
 * creates with the database's default collation. When the statistics table
 * is older and has another collation (utf8mb4_unicode_ci next to
 * utf8mb4_unicode_520_ci), the upgrade's join by name fails with "Illegal
 * mix of collations" on every run, every 5 minutes, and never finishes.
 * While that upgrade is pending, and only during Burst's upgrade runs, that
 * one statement compares the names in the lookup table's collation, so the
 * upgrade finishes and Burst drops the old columns itself. Burst's tables
 * are not changed.
 *
 * LiteSpeed Cache 7.9.1's crawler plans each turn for 900 seconds and raises
 * max_execution_time to match, but LiteSpeed hosts such as Hostinger end a
 * PHP request at 300 seconds whatever PHP allows. The turn is killed
 * partway, its lane file (wp-content/litespeed/crawler/meta.data.pid) stays,
 * and LiteSpeed Cache ignores that file only once it is an hour old, so
 * the crawler worked about 5 minutes an hour. Its LITESPEED_CRAWLER_DURATION
 * constant is now 240 seconds unless the site defines it, so each turn ends
 * cleanly and the next one, 10 minutes later, carries on
 * (seoprostack_litespeed_crawler_duration filter; 0 leaves it alone).
 * LiteSpeed Cache 7.x also defaults to 3 concurrent curl_multi threads with
 * 500 microseconds between requests (LITESPEED_CRAWLER_THREADS and
 * LITESPEED_CRAWLER_USLEEP constants; DB writes to crawler-threads and
 * crawler-usleep are ignored), which can overwhelm shared hosting accounts
 * that cap new MySQL connections per second across all installs under one
 * system user. LITESPEED_CRAWLER_THREADS is now 1 and
 * LITESPEED_CRAWLER_USLEEP is now 1000000 (1 second) unless the site defines
 * them (seoprostack_litespeed_crawler_threads and
 * seoprostack_litespeed_crawler_usleep filters; 0 leaves LiteSpeed Cache's
 * own defaults), and SEOProStack_Litespeed_Crawler coordinates turns across
 * installs of the same system user.
 *
 * WordPress 6.9 and later (checked up to 7.1.3 and trunk) compare a table's
 * column type with the lower-case type in a plugin's CREATE TABLE statement
 * in dbDelta(), so a column whose choices have capitals, such as Tutor LMS
 * Pro 4.1.0's `status` enum('READ','UNREAD') in tutor_notifications, looks
 * changed every time and is altered again. Tutor LMS Pro runs dbDelta() for
 * that table on every request: an ALTER TABLE of 40-120 ms on each admin
 * screen and AJAX request. Such a column, when the table already has it
 * exactly as written, is left out of the statement, so dbDelta() leaves it
 * as it is. Any real difference is still altered, and new tables are
 * created as written.
 *
 * GOTMLS (Anti-Malware, checked with 4.23.90) uses do_not_allow for its
 * post types' read_post and edit_post capabilities. WordPress then records
 * do_not_allow as a meta capability, so checks without a post (the admin
 * bar's Add New menu) log a read_post notice on every admin screen. That
 * one mapping is removed after any post type is registered: do_not_allow
 * stays WordPress's "nobody" capability, and the plugin's posts stay denied.
 * Other plugins that make the same mapping are handled too.
 *
 * Kadence Blocks 3.8.0's design tokens answer every read of a Kadence theme
 * palette colour (the kadence_palette_option filter) with the active
 * palette's colour, whichever palette was asked for: the filter is not told.
 * Kadence Pro's dark mode asks for its dark palette, so dark mode got the
 * light colours: the page stayed light and a dark mode logo (light artwork
 * on a transparent background) vanished on the white header. The palette
 * asked for is read from the theme's palette_option() call; when it is not
 * the active one and Kadence Blocks changed the colour, the theme's colour
 * stays. A read from elsewhere is told by its colour. Reads of the active
 * palette keep the token colours.
 *
 * Kadence Blocks 3.8's Style Library colours (checked with 3.8.1) stayed
 * light in Kadence Pro's dark mode. Its design tokens are printed on :root
 * with fixed colours: the nine palette primitives copy palette 1 to 9, and
 * the semantic and preset tokens built on them resolve there too. Kadence
 * Pro's dark mode changes the palette on the body only, so a heading given
 * the Style Library's "Strongest" colour kept its black on a background that
 * turned dark. On the dark body, the primitives now follow the body's
 * palette, and the token declarations that read them are repeated there so
 * they resolve against it. Light mode, other tokens, and token values a
 * breakpoint changes are left as Kadence Blocks prints them.
 *
 * Kadence Pro's dark mode (checked with 1.2.6) flashed twice. Its switch
 * swaps the body's color-switch-light/-dark class, so palette colours change
 * at once, but elements with a CSS transition (social icons, buttons, menu
 * links, the switch itself) faded from the old colours for 0.2-0.3 s: light
 * icon squares on a dark bar. And page caches serve every visitor the same
 * light page, which Kadence turns dark only once the page has loaded, so a
 * visitor who chose dark saw each page light first. The saved choice (Kadence's
 * own cookie, or the system setting when Kadence follows it) is now applied as
 * the body opens, before anything is drawn, and transitions are off for the
 * two frames in which the palette changes. The switch-style toggle still
 * slides.
 *
 * Kadence Blocks Pro's query blocks (checked with 2.8.20.1) run their query
 * through rest_do_request() while the page renders. The first
 * rest_get_server() of a request fires rest_api_init, so every plugin
 * registers all its REST routes for a page that uses none of them: about
 * 450 ms of a 700 ms query block on a site with WooCommerce, MCP Adapter
 * and Fluent's apps. While a query block whose query has not run renders,
 * a server holding only the query loop route (as Kadence registers it)
 * stands in as the global one, so Kadence's own request is answered there
 * with WordPress's usual checks and filters. It stops standing in as soon
 * as a dispatch starts and after the block, so any other REST use gets the
 * full server as before. REST requests (the editor, Kadence's filters
 * reloading results) already have the full server and are not changed.
 *
 * Those REST requests send the nonce the page was built with, and cached
 * pages outlive it (12 to 24 hours; LiteSpeed Cache keeps pages a week,
 * Cloudflare a day). WordPress answers an expired nonce with 403
 * rest_cookie_invalid_nonce even for a visitor who is not logged in, so
 * Kadence's filters and further pages failed on older cached pages, as did
 * other plugins' requests from them. For a visitor with no login, a refused
 * nonce is now answered as a request without one, as anonymous, which core
 * already accepts; logged-in users keep the error (#1573).
 *
 * Fluent Forms prints the nonce for removing an attached file
 * (file_delete_nonce, action fluentform_file_delete) into the page too, and
 * Fluent Forms Pro (checked with 6.2.15) always checks it, unlike uploads
 * and submissions, whose nonce check is off by default. On a page cached
 * for over a day, a visitor who is not logged in could attach a file but
 * not remove it: 403 "Security check failed". Before Fluent's handler for
 * visitors who are not logged in, a refused nonce is replaced with a fresh
 * one. Every such visitor gets the same nonce, from any page with a form,
 * so an expired one guards nothing a fresh one does not; Fluent still
 * checks that the file belongs to the upload. Logged-in users keep the
 * check (#1579).
 *
 * The Kadence theme (checked with 1.5.2) reads its settings with
 * get_theme_mod() over 1,300 times as it builds a page's CSS, and each read
 * decodes the whole theme_mods option again (37 KB on one site: 250 ms per
 * page). The decoded value is kept for the rest of the request and given
 * through the option's own filters; a changed stored value is decoded again.
 *
 * The Kadence theme's and Kadence Blocks' Load Google Fonts locally (WPTT's
 * web font loader, checked with Kadence 1.5.2) keeps each font file's
 * absolute path in the downloaded_font_files option and, when it writes a
 * stylesheet to wp-content/fonts/, turns each path into an address by
 * replacing this install's wp-content path with its address. It trusts a
 * stored path whenever the file is at today's path, so a path that names
 * another folder stays: after a search-replace of the site's address where
 * the hosting folder is named after it (as on Hostinger), or a database
 * copied from another install (#1577). The replace then misses and the
 * stylesheet, kept until the file is deleted, gives the server path as each
 * font's address: every font 404s and headings lose their font (#1638).
 * While it reads the option, entries outside this install's wp-content (or
 * WPTT's filtered base path) are left out, so it stores this install's path
 * for a font file that is there and downloads a missing one. A stylesheet
 * written before stays until `wp seoprostack health --repair` removes it.
 *
 * Image Copytrack 1.2.4's vendor script uses regeneratorRuntime but declares
 * only wp-element and wp-i18n as dependencies. On screens where no other
 * plugin loads the runtime first, including Add Plugins and View details,
 * it throws "regeneratorRuntime is not defined". Its registered vendor
 * handle now depends on WordPress's regenerator-runtime too.
 *
 * Hreflang Manager (checked with 1.33) loads a block editor stylesheet whose
 * rule for its connections window, .components-base-control
 * .components-base-control__field{margin:0 24px 8px}, is not limited to that
 * window, so every field in every block's settings moved 24 px in from each
 * side, with 8 px below: Kadence's unit boxes (px beside Max Width, the unit
 * beside Line Height) and switches stood apart from their fields. Outside
 * that window the fields keep their own margins (none in WordPress 7.1).
 *
 * Kadence Blocks' link field (Text Wrap Link and other links, checked with
 * 3.8.0 and 3.8.1) sizes its Submit icon to 16 px, but that SVG has no
 * viewBox, so only its top left showed beside the address; and WordPress's
 * 40 px text fields made the address taller than the 38 px buttons beside
 * it. The icon is scaled whole and the address is as tall as the buttons.
 *
 * Lasso Lite (Simple URLs, checked with 161) loads Font Awesome 5's SVG
 * script on post editor screens, which turns every element with Font
 * Awesome's class into an SVG. EventON's tooltips (checked with EventON Lite
 * 2.5.10) have the class but no icon, so each becomes Font Awesome's
 * "missing icon", with four endless SVG animations: 2,200 on the editor,
 * hidden in EventON's shortcode window. The browser still ran them on every
 * frame, so each frame took 40-80 ms and everything in the editor (opening
 * Kadence's icon picker: 0.5 s of 1.25 s) waited for them. Their animations
 * are removed after each Font Awesome pass; the icons stay, still. Font
 * Awesome's real icons have no SVG animations, and its showMissingIcons
 * option would not help: an element without an icon name gets the missing
 * icon anyway.
 *
 * Tutor LMS Pro's Notifications add-on answers its push service worker
 * (/tutor-push-notification.js) from PHP, and browsers check it on many
 * page views; it is written to the site's root folder so the web server
 * answers it (SEOProStack_Tutor_Push_Worker, which explains the details).
 *
 * @package SEOProStack
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-tutor-push-worker.php';

class SEOProStack_Plugin_Fixes extends SEOProStack_Feature {

    const KEY = 'plugin_fixes';

    /** Freesoul Deactivate Plugins: PRO first, as it needs the free plugin. */
    const FDP = array(
        'freesoul-deactivate-plugins-pro/freesoul-deactivate-plugins-pro.php',
        'freesoul-deactivate-plugins/freesoul-deactivate-plugins.php',
    );

    /** Freesoul's must-use file, in WPMU_PLUGIN_DIR. */
    const FDP_MU = 'eos-deactivate-plugins.php';

    /** Sites checked for Freesoul on a network; more than this counts as in use. */
    const FDP_MAX_SITES = 1000;

    /**
     * Where Freesoul was deactivated in this request: 'site' and/or 'network'.
     *
     * @var array<string, bool>
     */
    private static $fdp_scopes = array();

    /** Whether the shutdown step is running (it deactivates too). */
    private static $fdp_finishing = false;

    /** Merkulove "Unity" classes: {Plugin} is the plugin's own namespace part. */
    const UNITY = '/^Merkulove\\\\(\w+)\\\\Unity\\\\(UnityActions|EnvatoItem)$/';

    /** Readabler's Design tab settings (an option). */
    const READABLER_DESIGN = 'mdp_readabler_design_settings';

    /**
     * Readabler's own Design tab defaults (2.0.20, its TabDesign fields),
     * as its form saves them: numbers from sliders are strings. Readabler
     * misspells the text magnifier background (rbga), which no browser reads.
     */
    const READABLER_DESIGN_DEFAULTS = array(
        'highlight_titles_style'                => 'solid',
        'highlight_titles_color'                => '#639af9',
        'highlight_titles_width'                => '2',
        'highlight_titles_offset'               => '2',
        'highlight_links_style'                 => 'solid',
        'highlight_links_color'                 => '#639af9',
        'highlight_links_width'                 => '2',
        'highlight_links_offset'                => '2',
        'text_magnifier_bg_color'               => 'rgba(255, 255, 255, 0.9)',
        'text_magnifier_color'                  => '#595959',
        'text_magnifier_font_size'              => '36',
        'reading_guide_width'                   => '500',
        'reading_guide_height'                  => '12',
        'reading_guide_background_color'        => '#0274e6',
        'reading_guide_border_color'            => '#000000',
        'reading_guide_border_width'            => '2',
        'reading_guide_border_radius'           => '10',
        'reading_guide_arrow'                   => '10',
        'reading_mask_height'                   => '100',
        'reading_mask_color'                    => 'rgba(0, 0, 0, 0.7)',
        'highlight_hover_style'                 => 'solid',
        'highlight_hover_color'                 => '#639af9',
        'highlight_hover_width'                 => '2',
        'highlight_hover_offset'                => '2',
        'highlight_focus_style'                 => 'solid',
        'highlight_focus_color'                 => '#639af9',
        'highlight_focus_width'                 => '2',
        'highlight_focus_offset'                => '2',
        'virtual_keyboard_layout'               => array('english'),
        'virtual_keyboard_bg_color'             => '#ececec',
        'virtual_keyboard_button_bg_color'      => '#ffffff',
        'virtual_keyboard_button_color'         => '#111111',
        'virtual_keyboard_bg_color_dark'        => '#000000CC',
        'virtual_keyboard_button_bg_color_dark' => 'rgba( 0, 0, 0, .5 )',
        'virtual_keyboard_button_color_dark'    => '#ffffff',
    );

    /** After a failed Tutor table repair, wait this long (a transient) before trying again. */
    const TUTOR_RETRY = 'seoprostack_tutor_tables_retry';

    /**
     * Products whose Themeum updater misreads an empty "no update" reply:
     * product slug => name and the constant holding the installed version.
     */
    const THEMEUM_PRODUCTS = array(
        'tutor-pro'                     => array('Tutor LMS Pro', 'TUTOR_PRO_VERSION'),
        'tutor-lms-certificate-builder' => array('Tutor LMS Certificate Builder', 'TUTOR_CB_VERSION'),
    );

    /** Tutor LMS Pro's updater class, whose current_screen closure forces update checks. */
    const TUTOR_PRO_UPDATER = 'TutorPRO\ThemeumUpdater\Update';

    /** After Comment Goblin's update server fails, answer from here (a site transient) until it runs out. */
    const CG_FAILED = 'seoprostack_comment_goblin_failed';

    /** MainWP Child's branding class, whose wp_footer callback prints the Global footer. */
    const MAINWP_BRANDING = 'MainWP\Child\MainWP_Child_Branding';

    /** .htaccess marker of the noabort rules. */
    const NOABORT_MARKER = 'SEO Pro Stack background requests';

    /** What the noabort block holds now (a hash, '' for none), as a site option. */
    const NOABORT_SYNCED = 'seoprostack_noabort_rules';

    /** Kadence Pro's Composer folder, below the plugins folder. */
    const KADENCE_PRO_VENDOR = 'kadence-pro/vendor';

    /** Whether Kadence Pro's class map has been cleaned in this request. */
    private static $kadence_pro_cleaned = false;

    /** First Kadence Blocks version whose design tokens answer every palette read with the active palette. */
    const KADENCE_TOKENS_FROM = '3.8.0';

    /** Kadence's palette complement marker (exactly this case): palette10 follows palette1. */
    const KADENCE_COMPLEMENT = '#FfFfFf';

    /** Kadence Pro's dark mode script handle. */
    const KADENCE_DARK_MODE = 'kadence-dark-mode';

    /** Class on <html> while the palette changes: transitions are off. */
    const KADENCE_SWITCHING = 'seoprostack-palette-switching';

    /** Kadence Blocks' style handle whose inline CSS holds the design tokens. */
    const KADENCE_TOKENS_HANDLE = 'kadence-blocks-global-variables';

    /** The selector Kadence Blocks prints its design tokens under. */
    const KADENCE_TOKENS_SCOPE = ':root,:root:where(.kb-tokens)';

    /**
     * Kadence Blocks' palette primitives (its 3.8 design token declarations)
     * and the Kadence palette slot each one stands for.
     */
    const KADENCE_TOKEN_SLOTS = array(
        '--kb-token--primitive--color--brand--primary'   => 1,
        '--kb-token--primitive--color--brand--secondary' => 2,
        '--kb-token--primitive--color--neutral--900'     => 3,
        '--kb-token--primitive--color--neutral--700'     => 4,
        '--kb-token--primitive--color--neutral--600'     => 5,
        '--kb-token--primitive--color--neutral--500'     => 6,
        '--kb-token--primitive--color--neutral--100'     => 7,
        '--kb-token--primitive--color--neutral--50'      => 8,
        '--kb-token--primitive--color--neutral--0'       => 9,
    );

    /**
     * The theme's colour for the palette slot being read, before Kadence
     * Blocks' filter: array(slot, colour), or null.
     *
     * @var array{0:string,1:mixed}|null
     */
    private static $kadence_read = null;

    /**
     * Kadence's palette sets (kadence_palette_sets()), decoded once per
     * stored kadence_global_palette value (the key).
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private static $kadence_active = array();

    /** Kadence Blocks Pro's query loop route, which its query blocks request while the page renders. */
    const KADENCE_QUERY_ROUTE = '/wp/v2/kadence_query/query';

    /** Kadence Blocks Pro's query loop REST controller. */
    const KADENCE_QUERY_CONTROLLER = 'Kadence_Blocks_Query_Loop_CPT_Rest_Controller';

    /** Last Kadence Blocks Pro release whose query route definition was checked. */
    const KADENCE_QUERY_CHECKED = '2.8.20.1'; // NOSONAR: a plugin version bound, not an IP address.

    /** Whether the query loop's own server is dispatching Kadence's request. */
    private static $kadence_query_dispatching = false;

    /**
     * Kadence theme mods, decoded once per stored value: site ID and option
     * name => array(stored value, decoded value).
     *
     * @var array<string, array{0:string,1:array<mixed>}>
     */
    private static $kadence_theme_mods = array();

    /** Hreflang Manager's block editor stylesheet handle. */
    const HREFLANG_EDITOR_STYLE = 'dahm-editor-css';

    /** AI Engine's tasks module, whose init callback reschedules its task runner when it is late. */
    const MWAI_TASKS = 'Meow_MWAI_Modules_Tasks';

    /** WP Crontrol's notice about DISABLE_WP_CRON (its wp_admin_notice() id). */
    const CRONTROL_NOTICE = 'crontrol-status-notice';

    /**
     * Schedules of hosts' tasks stored in each site's cron option (name =>
     * interval in seconds), by site ID, found once per request.
     *
     * @var array<int, array<string, int>>
     */
    private static $host_schedules = array();

    /** LiteSpeed Cache crawler turn, in seconds: under the 300 seconds LiteSpeed hosts such as Hostinger allow a request. */
    const LSC_CRAWLER_DURATION = 240;

    /** LiteSpeed Cache crawler concurrent threads: 1 avoids bursting shared hosts' new-connection-per-second caps. */
    const LSC_CRAWLER_THREADS = 1;

    /** LiteSpeed Cache crawler delay between requests, in microseconds (1 second). */
    const LSC_CRAWLER_USLEEP = 1000000;

    /** Burst Statistics' option that is set while its lookup-table upgrade is pending. */
    const BURST_UPGRADE = 'burst_db_upgrade_upgrade_lookup_tables';

    /**
     * Collation to compare each Burst Statistics item's names in ('' for
     * none), found once per request.
     *
     * @var array<string, string>
     */
    private static $burst_collations = array();

    /**
     * Settings.
     *
     * @return array
     */
    public static function settings() {
        return array(
            self::KEY => array(
                'type'        => 'bool',
                // On by default at the owner's request: each fix only undoes a bug.
                'default'     => true,
                'tab'         => 'plugins',
                'label'       => __('Fixes for other plugins', 'seoprostack'),
                'description' => __('Works around bugs in other plugins that slow your site down, without changing their settings. Lasso Lite (Simple URLs) stops contacting its server on every admin screen. Deactivating Freesoul Deactivate Plugins or its PRO add-on deactivates both and removes the must-use file it leaves behind. Readabler no longer contacts its server on every Plugins screen load, or stops that screen with a critical error when it cannot, and its ADHD Friendly profile and Reading Mask no longer cover the whole page, taking every click, when no reading mask height is saved. Tutor LMS Pro and Tutor LMS Certificate Builder stop adding warnings to the debug log when there is no update. Tutor LMS gets its order, cart and coupon tables on every site of a network. Tutor LMS Pro no longer makes the Plugins screen check every plugin for updates on each load, and the web server answers its push notification worker as a file instead of starting WordPress each time a browser checks it; once its Notifications add-on is off, browsers remove the worker. Comment Goblin no longer waits for its update server on every admin screen while that server fails. MainWP Child no longer prints its Branding "Global footer" text, unstyled, below every front-end page, and its Contact Support email gets the client\'s address as Reply-To, so replies reach them when your mail plugin sends from the site\'s address. On LiteSpeed servers, all requests, including visitor pages, WordPress cron and Action Scheduler, keep running after a disconnect, within normal PHP and server time limits, through a few lines at the top of .htaccess. Abandoned requests still use CPU. Kadence Pro no longer causes "Failed opening" warnings when other plugins load shared code. WP Crontrol says whether the server\'s cron job runs, instead of only that DISABLE_WP_CRON is set. On Hostinger, a server cron job no longer fills the error log with "invalid_schedule" errors for the Monarx security agent\'s tasks (mnx_versions_cron_event). Burst Statistics finishes its database upgrade instead of logging a database error every 5 minutes when its tables differ in collation. LiteSpeed Cache\'s crawler works in turns short enough for LiteSpeed hosts, instead of being stopped partway and waiting an hour. Scheduled tasks are much less likely to be lost or copied when requests overlap, extra copies (AI Engine, Link Whisper, Freemius, MainWP Child) are removed in each cron run, and AI Engine no longer reschedules its task runner from visitors\' page loads when it is late. Tutor LMS Pro, and other plugins whose tables have a column of choices in capitals, no longer change their table on every request. Kadence Pro\'s dark mode keeps its dark colours with Kadence Blocks 3.8.0 or later, instead of staying light and hiding a dark mode logo, and colours chosen from Kadence Blocks\' Style Library change with it. Kadence Pro\'s dark mode switches without a flash: icons and buttons change colour with the page instead of fading from the old colours, and cached pages open in the visitor\'s chosen mode instead of light first. Pages with a Kadence Blocks Pro query loop no longer start every plugin\'s REST API to run it, and the Kadence theme decodes its settings once per page instead of over a thousand times. After a site moves to a new address or server, Kadence\'s local Google Fonts keep working instead of giving server folder paths as font addresses, which fail to load. On pages cached for over a day, Kadence\'s query loop filters and further pages, and other plugins\' requests from the page, keep working for visitors who are not logged in, instead of failing with "Cookie check failed" once the page\'s security code has expired, and so does removing a file attached to a Fluent Forms upload field ("Security check failed" before). Hreflang Manager no longer moves the fields in block settings away from their unit boxes and labels, and Kadence Blocks\' link fields show their whole Submit icon, level with the buttons beside them. With Lasso Lite, EventON\'s hidden tooltip icons no longer animate on every frame and slow down the whole block editor. Turn this off if a fix causes a problem.', 'seoprostack'),
            ),
        );
    }

    /**
     * Register hooks. Each filter belongs to the plugin it fixes, or checks
     * the request address first, and costs nothing when that plugin is not
     * active.
     */
    public static function boot() {
        if (is_admin()) {
            // Also when switched off, to remove the block.
            add_action('admin_init', array(__CLASS__, 'noabort_maybe_sync'));
        }
        // Also when switched off, to remove its file.
        SEOProStack_Tutor_Push_Worker::boot(self::enabled());
        if (!self::enabled()) {
            return;
        }
        add_filter('lasso_lite_estimate_earning_site_id', array(__CLASS__, 'lasso_site_id'));
        add_action('deactivated_plugin', array(__CLASS__, 'fdp_deactivated'), 10, 2);
        add_action('deleted_plugin', array(__CLASS__, 'fdp_deleted'), 10, 2);
        // A file left by an earlier deactivation, or by removing the plugin
        // folders by hand.
        add_action('load-plugins.php', array(__CLASS__, 'fdp_remove_mu'));
        // Before Merkulove's own callbacks, which use priority 10.
        add_action('load-plugins.php', array(__CLASS__, 'unity_skip_request'), 0);
        add_action('admin_notices', array(__CLASS__, 'unity_drop_throwing_notice'), 0);
        // Saved settings, and none saved yet. Readabler reads them on init.
        add_filter('option_' . self::READABLER_DESIGN, array(__CLASS__, 'readabler_design_defaults'));
        add_filter('default_option_' . self::READABLER_DESIGN, array(__CLASS__, 'readabler_design_defaults'));
        // Replies from the server, and replies a filter made up instead
        // (WordPress returns those without the http_response filter).
        add_filter('http_response', array(__CLASS__, 'themeum_no_update'), 10, 3);
        add_filter('pre_http_request', array(__CLASS__, 'themeum_no_update'), PHP_INT_MAX, 3);
        add_filter('dbdelta_create_queries', array(__CLASS__, 'tutor_create_queries'));
        // Before Tutor's upgrader, which uses priority 10.
        add_action('admin_init', array(__CLASS__, 'tutor_repair_tables'), 5);
        // Before Tutor LMS Pro's closure, which uses priority 10.
        add_action('current_screen', array(__CLASS__, 'tutor_pro_no_forced_check'), 0);
        if (is_admin()) {
            add_action('current_screen', array(__CLASS__, 'tutor_admin_body_classes'), 0);
        }
        add_filter('pre_http_request', array(__CLASS__, 'cg_skip_failed'), 10, 3);
        add_action('http_api_debug', array(__CLASS__, 'cg_note_failure'), 10, 5);
        // Before MainWP Child's callback, which uses priority 15.
        add_action('wp_footer', array(__CLASS__, 'mainwp_no_front_end_footer'), 0);
        add_filter('mainwp_child_contact_support_mail_headers', array(__CLASS__, 'mainwp_support_reply_to'), 10, 3);
        // Before WP Crontrol's status notice, which uses priority 20.
        add_action('crontrol/tab-header', array(__CLASS__, 'crontrol_status'), 19);
        self::boot_kadence();
        // WPTT's web font loader (the Kadence theme, Kadence Blocks and other
        // themes): get_network_option() applies it on single sites too. Last,
        // so it sees the value other filters give.
        add_filter('site_option_downloaded_font_files', array(__CLASS__, 'wptt_font_cache'), PHP_INT_MAX);
        // After core's nonce check (rest_cookie_check_errors, priority 100).
        add_filter('rest_authentication_errors', array(__CLASS__, 'rest_anonymous_nonce'), 101);
        if (wp_doing_ajax()) {
            // Before Fluent Forms Pro's handler, which uses priority 10.
            add_action('wp_ajax_nopriv_fluentform_delete_uploaded_file', array(__CLASS__, 'fluentforms_file_delete_nonce'), 9);
        }
        self::boot_litespeed_crawler();
        // wp-cron.php defines DOING_CRON before loading WordPress; WP-CLI
        // runs tasks (wp cron event run) without it.
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            // Last, so a schedule other code registers is kept as it is.
            // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the host's own interval, stored with its task; no new schedule of SEO Pro Stack's.
            add_filter('cron_schedules', array(__CLASS__, 'host_cron_schedules'), PHP_INT_MAX);
        }
        // Writes of the scheduled tasks list keep other requests' changes,
        // and cron runs remove extra copies of recurring tasks.
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-cron-list.php';
        SEOProStack_Cron_List::init();
        if (class_exists(self::MWAI_TASKS, false)) {
            // Before AI Engine's own check, which uses priority 15.
            add_action('init', array(__CLASS__, 'mwai_runner_check'), 14);
        }
        // Around Burst Statistics' database upgrade, which runs from its cron
        // tasks and, when cron cannot start, from its dashboard on admin_init:
        // before its callbacks (priority 10) and after them.
        foreach (array('burst_upgrade_iteration', 'burst_daily') as $hook) {
            add_action($hook, array(__CLASS__, 'burst_collation_start'), 0);
            add_action($hook, array(__CLASS__, 'burst_collation_stop'), PHP_INT_MAX);
        }
        if (is_admin()) {
            add_action('admin_init', array(__CLASS__, 'burst_collation_dashboard'), 0);
            add_action('admin_init', array(__CLASS__, 'burst_collation_stop'), PHP_INT_MAX);
            // After Copytrack registers its scripts at priority 10, before printing.
            add_action('admin_enqueue_scripts', array(__CLASS__, 'copytrack_runtime'), 100);
            // Last, after Hreflang Manager and Kadence Blocks enqueue their styles.
            add_action('enqueue_block_editor_assets', array(__CLASS__, 'editor_field_css'), PHP_INT_MAX);
            // After Lasso Lite enqueues Font Awesome at priority 10.
            add_action('admin_enqueue_scripts', array(__CLASS__, 'lasso_still_missing_icons'), 100);
        }
    }

    /**
     * Register Kadence theme and Kadence Blocks compatibility hooks.
     */
    private static function boot_kadence() {
        // Around Kadence Blocks' design token filter, which uses priority 10.
        if (defined('KADENCE_BLOCKS_VERSION') && version_compare((string) KADENCE_BLOCKS_VERSION, self::KADENCE_TOKENS_FROM, '>=')) {
            add_filter('kadence_palette_option', array(__CLASS__, 'kadence_palette_before'), 9, 2);
            add_filter('kadence_palette_option', array(__CLASS__, 'kadence_palette_after'), 11, 2);
        }
        if (!is_admin()) {
            // First thing in the body, before anything is drawn.
            add_action('wp_body_open', array(__CLASS__, 'kadence_dark_mode_script'), 0);
            if (defined('KBP_VERSION')) {
                // Last, so a block another filter answers is left alone.
                add_filter('pre_render_block', array(__CLASS__, 'kadence_query_server'), PHP_INT_MAX, 2);
                add_filter('render_block', array(__CLASS__, 'kadence_query_server_done'), PHP_INT_MAX);
            }
        }
        if ('kadence' === get_template()) {
            // Last, so a value another filter gives is kept.
            add_filter('pre_option_theme_mods_' . get_stylesheet(), array(__CLASS__, 'kadence_theme_mods'), PHP_INT_MAX, 2);
        }
    }

    /**
     * Bound LiteSpeed Cache crawler constants and register the per-UID cron gate.
     */
    private static function boot_litespeed_crawler() {
        // Now (init, priority 0): LiteSpeed Cache reads the constants when a
        // crawl starts and in its role simulation (init, priority 5).
        self::litespeed_crawler_duration();
        self::litespeed_crawler_threads();
        self::litespeed_crawler_usleep();
        if (defined('LSCWP_V') && class_exists('SEOProStack_Litespeed_Crawler')) {
            SEOProStack_Litespeed_Crawler::hook_cron_gate();
        }
    }

    /**
     * Stop the endless animations of Font Awesome's "missing icon", which
     * Lasso Lite's Font Awesome draws for EventON's tooltips (see the file
     * docblock): after each Font Awesome pass, which ends by adding its
     * fontawesome-i2svg-complete class to the html element.
     */
    public static function lasso_still_missing_icons() {
        $handle = 'surl-lasso-icons';
        if (!wp_script_is($handle, 'enqueued')) {
            return;
        }
        wp_add_inline_script(
            $handle,
            '(function(){var h=document.documentElement;function still(){var a=document.querySelectorAll("svg[data-fa-i2svg] animate");for(var i=0;i<a.length;i++){a[i].parentNode.removeChild(a[i]);}}'
            . 'if(window.MutationObserver){new MutationObserver(function(){if(h.classList.contains("fontawesome-i2svg-complete")){still();}}).observe(h,{attributes:true,attributeFilter:["class"]});}})();'
        );
    }

    /**
     * Keep block settings fields in place: undo Hreflang Manager's field
     * margins outside its connections window, and size Kadence Blocks' link
     * field to its buttons with its whole Submit icon.
     */
    public static function editor_field_css() {
        if (wp_style_is(self::HREFLANG_EDITOR_STYLE, 'enqueued')) {
            // Its own window (.dahm-single-connection) keeps them; in panel rows WordPress inherits the bottom margin.
            wp_add_inline_style(
                self::HREFLANG_EDITOR_STYLE,
                '.components-base-control:not(.dahm-single-connection *) .components-base-control__field{margin:0}'
                . '.components-panel__row .components-base-control:not(.dahm-single-connection *) .components-base-control__field{margin-bottom:inherit}'
            );
        }
        if (defined('KADENCE_BLOCKS_VERSION')) {
            $handle = 'seoprostack-kadence-fields';
            wp_register_style($handle, false, array(), SEOPROSTACK_VERSION);
            wp_enqueue_style($handle);
            // The icon is 24 px without a viewBox: drawn at 24 px, scaled to Kadence's 16 px.
            wp_add_inline_style(
                $handle,
                '.kb-side-link-control .kb-side-link-control-inner-row .kb-search-url-input input{min-height:0;height:36px}'
                . '.kb-side-link-control .kb-side-link-control-inner-row .kb-search-url-submit.components-button svg{width:24px;height:24px;margin:-4px;transform:scale(.6667)}'
            );
        }
    }

    /**
     * Supply Copytrack's missing generator runtime dependency wherever its
     * vendor handle is registered. Do not enqueue either script on its own.
     */
    public static function copytrack_runtime() {
        $scripts = wp_scripts();
        $handle  = 'mct_image_copytrack-vendor';
        if (!isset($scripts->registered[$handle]) || !wp_script_is('regenerator-runtime', 'registered')) {
            return;
        }
        if (!in_array('regenerator-runtime', $scripts->registered[$handle]->deps, true)) {
            $scripts->registered[$handle]->deps[] = 'regenerator-runtime';
        }
    }

    /**
     * Give LiteSpeed Cache's crawler turns that end before the host stops
     * the request (see the file docblock), unless the site sets its own.
     */
    private static function litespeed_crawler_duration() {
        if (!defined('LSCWP_V') || defined('LITESPEED_CRAWLER_DURATION')) {
            return;
        }

        /**
         * Filter how long each LiteSpeed Cache crawler turn runs, in seconds.
         *
         * @param int $seconds Seconds; keep it under the most the host lets a request run. 0 leaves LiteSpeed Cache's own 900.
         */
        $seconds = (int) apply_filters('seoprostack_litespeed_crawler_duration', self::LSC_CRAWLER_DURATION);
        if ($seconds > 0) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- LiteSpeed Cache's own constant, which it reads.
            define('LITESPEED_CRAWLER_DURATION', $seconds);
        }
    }

    /**
     * Limit LiteSpeed Cache's crawler to one concurrent thread (see the file
     * docblock), unless the site defines its own constant.
     */
    private static function litespeed_crawler_threads() {
        if (!defined('LSCWP_V') || defined('LITESPEED_CRAWLER_THREADS')) {
            return;
        }

        /**
         * Filter how many concurrent threads LiteSpeed Cache's crawler uses.
         *
         * @param int $threads Threads; 0 leaves LiteSpeed Cache's own 3.
         */
        $threads = (int) apply_filters('seoprostack_litespeed_crawler_threads', self::LSC_CRAWLER_THREADS);
        if ($threads > 0) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- LiteSpeed Cache's own constant, which it reads.
            define('LITESPEED_CRAWLER_THREADS', $threads);
        }
    }

    /**
     * Pause between LiteSpeed Cache's crawler requests (see the file
     * docblock), unless the site defines its own constant.
     */
    private static function litespeed_crawler_usleep() {
        if (!defined('LSCWP_V') || defined('LITESPEED_CRAWLER_USLEEP')) {
            return;
        }

        /**
         * Filter how long LiteSpeed Cache's crawler waits between requests, in microseconds.
         *
         * @param int $microseconds Microseconds; 0 leaves LiteSpeed Cache's own 500.
         */
        $microseconds = (int) apply_filters('seoprostack_litespeed_crawler_usleep', self::LSC_CRAWLER_USLEEP);
        if ($microseconds > 0) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- LiteSpeed Cache's own constant, which it reads.
            define('LITESPEED_CRAWLER_USLEEP', $microseconds);
        }
    }

    /**
     * Burst Statistics' dashboard, which runs a step of its database upgrade
     * itself when cron cannot start: watch its queries there too.
     */
    public static function burst_collation_dashboard() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen this is; nothing is saved.
        if (isset($_GET['page']) && 'burst' === $_GET['page']) {
            self::burst_collation_start();
        }
    }

    /**
     * While Burst Statistics' lookup-table upgrade is pending, compare the
     * names in its join in one collation (burst_lookup_collation()).
     * Nothing is added when Burst is not active or that upgrade is done.
     */
    public static function burst_collation_start() {
        if (defined('BURST_VERSION') && get_option(self::BURST_UPGRADE)) {
            add_filter('query', array(__CLASS__, 'burst_lookup_collation'));
        }
    }

    /**
     * Burst Statistics' upgrade step has run: stop watching queries.
     */
    public static function burst_collation_stop() {
        remove_filter('query', array(__CLASS__, 'burst_lookup_collation'));
    }

    /**
     * Burst Statistics' lookup-table upgrade joins {prefix}burst_statistics
     * to a lookup table by name (p.{item} = m.name). When the two columns
     * differ in collation, as when the statistics table is older than the
     * database's default collation that the lookup tables were created
     * with, MySQL and MariaDB refuse the join ("Illegal mix of collations")
     * and the upgrade fails on every run. Only that statement is changed:
     * the statistics side is compared in the lookup table's collation
     * (keeping the lookup table's index on name usable), when both columns
     * share a character set.
     *
     * @param mixed $query SQL statement.
     * @return mixed
     */
    public static function burst_lookup_collation($query) {
        global $wpdb;
        if (!is_string($query) || false === strpos($query, '999999')) {
            return $query;
        }
        $burst = preg_quote($wpdb->prefix . 'burst_', '/');
        $match = preg_match(
            '/^(?P<head>\s*UPDATE\s+' . $burst . 'statistics\s+AS\s+t\s+JOIN\s+\(\s*'
            . 'SELECT\s+p\.(?P<item>browser_version|browser|device|platform)\s*,\s*p\.ID\s*,\s*COALESCE\(\s*m\.ID\s*,\s*0\s*\)\s+AS\s+(?P=item)_id\s+'
            . 'FROM\s+' . $burst . 'statistics\s+p\s+'
            . 'LEFT\s+JOIN\s+' . $burst . '(?P=item)s\s+m\s+ON\s+)p\.(?P=item)'
            . '(?P<tail>\s*=\s*m\.name\s+WHERE\s+p\.(?P=item)_id\s*=\s*999999\s+LIMIT\s+\d+\s*\)\s+'
            . 'AS\s+s\s+ON\s+t\.ID\s*=\s*s\.ID\s+SET\s+t\.(?P=item)_id\s*=\s*s\.(?P=item)_id\s*;?\s*)$/i',
            $query,
            $parts
        );
        if (1 !== $match) {
            return $query;
        }
        $collation = self::burst_join_collation($parts['item']);
        if ('' === $collation) {
            return $query;
        }
        return $parts['head'] . 'p.' . $parts['item'] . ' COLLATE ' . $collation . $parts['tail'];
    }

    /**
     * The collation to compare a Burst Statistics item's names in: its
     * lookup table's, when that differs from the statistics column's and
     * both share a character set (COLLATE needs the same one); '' when
     * nothing needs changing. Read once per item and request.
     *
     * @param string $item browser, browser_version, device or platform.
     * @return string
     */
    private static function burst_join_collation($item) {
        global $wpdb;
        if (isset(self::$burst_collations[$item])) {
            return self::$burst_collations[$item];
        }
        self::$burst_collations[$item] = '';
        $statistics = $wpdb->prefix . 'burst_statistics';
        $lookup     = $wpdb->prefix . 'burst_' . $item . 's';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the two columns' collations, read once while Burst's upgrade runs.
        $rows    = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT TABLE_NAME AS tbl, CHARACTER_SET_NAME AS charset, COLLATION_NAME AS coll FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = %s AND COLUMN_NAME = %s) OR (TABLE_NAME = %s AND COLUMN_NAME = %s))',
                $statistics,
                $item,
                $lookup,
                'name'
            )
        );
        $columns = array();
        foreach ((array) $rows as $row) {
            $columns[0 === strcasecmp((string) $row->tbl, $statistics) ? 'statistics' : 'lookup'] = $row;
        }
        if (isset($columns['statistics'], $columns['lookup'])) {
            $from = $columns['statistics'];
            $to   = $columns['lookup'];
            if ((string) $from->charset === (string) $to->charset && (string) $from->coll !== (string) $to->coll
                && preg_match('/^\w+$/', (string) $to->coll)) {
                self::$burst_collations[$item] = (string) $to->coll;
            }
        }
        return self::$burst_collations[$item];
    }

    /**
     * Register the schedules of hosts' tasks that their agent registers only
     * on web requests (Hostinger's Monarx: mnx_ten_minutes), with the
     * interval stored with the task, so running such a task from the command
     * line can reschedule it instead of logging invalid_schedule and
     * dropping it. Only missing schedules, and only for hosts' tasks.
     *
     * @param mixed $schedules Schedules by name.
     * @return mixed
     */
    public static function host_cron_schedules($schedules) {
        if (!is_array($schedules) || !function_exists('_get_cron_array')) {
            return $schedules;
        }
        $site = get_current_blog_id();
        if (!isset(self::$host_schedules[$site])) {
            self::$host_schedules[$site] = self::collect_host_schedules();
        }
        foreach (self::$host_schedules[$site] as $name => $interval) {
            if (!isset($schedules[$name])) {
                // Not translated: this filter can run before translations load.
                $schedules[$name] = array(
                    'interval' => $interval,
                    'display'  => $name,
                );
            }
        }
        return $schedules;
    }

    /**
     * Collect custom schedule intervals stored on host-agent cron tasks.
     *
     * @return array<string, int>
     */
    private static function collect_host_schedules() {
        $found    = array();
        $prefixes = class_exists('SEOProStack_Database_Cleanup', false) ? SEOProStack_Database_Cleanup::HOST_CRON : array('mnx_');
        foreach ((array) _get_cron_array() as $hooks) {
            if (!is_array($hooks)) {
                continue;
            }
            foreach ($hooks as $hook => $events) {
                if (is_array($events) && self::is_host_task((string) $hook, $prefixes)) {
                    self::collect_host_task_schedules($events, $found);
                }
            }
        }
        return $found;
    }

    /**
     * Record schedule intervals from one host task's scheduled events.
     *
     * @param array              $events Events queued for one hook.
     * @param array<string, int> $found  Collected schedule => interval map.
     */
    private static function collect_host_task_schedules(array $events, array &$found) {
        foreach ($events as $event) {
            if (is_array($event) && !empty($event['schedule']) && is_string($event['schedule'])
                && isset($event['interval']) && (int) $event['interval'] > 0) {
                $found[$event['schedule']] = (int) $event['interval'];
            }
        }
    }

    /**
     * Whether a task belongs to a host's agent.
     *
     * @param string   $hook     Task (hook) name.
     * @param string[] $prefixes Hosts' task name prefixes.
     * @return bool
     */
    private static function is_host_task($hook, array $prefixes) {
        foreach ($prefixes as $prefix) {
            if (0 === strpos($hook, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Put mwai_runner() in place of AI Engine's ensure_cron_scheduled(),
     * which runs on every request (init, priority 15) and, when its task
     * runner is more than 5 minutes late, removes it and schedules it again
     * a minute later. Left alone when AI Engine's settings cannot be read.
     */
    public static function mwai_runner_check() {
        global $wp_filter, $mwai_core;
        if (!isset($wp_filter['init']->callbacks[15]) || !is_object($mwai_core) || !method_exists($mwai_core, 'get_option')) {
            return;
        }
        foreach ($wp_filter['init']->callbacks[15] as $callback) {
            $function = $callback['function'];
            if (is_array($function) && is_object($function[0]) && 'ensure_cron_scheduled' === $function[1]
                && is_a($function[0], self::MWAI_TASKS)) {
                remove_action('init', $function, 15);
                add_action('init', array(__CLASS__, 'mwai_runner'), 15);
                return;
            }
        }
    }

    /**
     * What AI Engine's ensure_cron_scheduled() does, without rescheduling a
     * runner that is late: the runner for its developer mode (every 5
     * seconds) or not (every minute) is scheduled when missing, and the other
     * one removed. A late runner is due, so the next cron run runs it;
     * removing it and scheduling it a minute later, from visitors' pages,
     * wrote the scheduled tasks list on page loads and pushed the runner
     * past each cron run that came every 5 minutes. AI Engine's Reset and
     * its developer mode switch still remove and schedule it themselves.
     */
    public static function mwai_runner() {
        global $mwai_core;
        $dev      = is_object($mwai_core) && method_exists($mwai_core, 'get_option') && $mwai_core->get_option('dev_mode');
        $hook     = $dev ? 'mwai_tasks_internal_dev_run' : 'mwai_tasks_internal_run';
        $opposite = $dev ? 'mwai_tasks_internal_run' : 'mwai_tasks_internal_dev_run';
        if (wp_next_scheduled($opposite)) {
            wp_clear_scheduled_hook($opposite);
        }
        if (!wp_next_scheduled($hook)) {
            wp_schedule_event(time() + ($dev ? 5 : 60), $dev ? 'five_seconds' : 'one_minute', $hook);
        }
    }

    /**
     * WP Crontrol's screen: with DISABLE_WP_CRON set, have its notice say
     * whether the server's cron job runs.
     */
    public static function crontrol_status() {
        if (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) {
            return;
        }
        add_filter('wp_admin_notice_markup', array(__CLASS__, 'crontrol_status_markup'), 10, 3);
    }

    /**
     * Replace WP Crontrol's DISABLE_WP_CRON notice with how late the
     * scheduled events are. Only the notice that names the constant (in
     * any language, as WP Crontrol puts the name in with %s): the same
     * notice naming a cron runner plugin (Cavalcade, Cron Control) stays.
     *
     * @param string $markup  Notice markup.
     * @param string $message Notice message.
     * @param array  $args    Notice arguments.
     * @return string
     */
    public static function crontrol_status_markup($markup, $message, $args) {
        // wp_get_admin_notice() (WordPress 6.4) runs this filter, so it is there.
        if (!is_array($args) || !isset($args['id']) || self::CRONTROL_NOTICE !== $args['id']
            || false === strpos((string) $message, 'DISABLE_WP_CRON') || !function_exists('wp_get_admin_notice')) {
            return $markup;
        }
        // Once, and not for the notice made here.
        remove_filter('wp_admin_notice_markup', array(__CLASS__, 'crontrol_status_markup'), 10);
        $event = SEOProStack_Hosting_Needs::overdue_event();
        if ($event && $event['late'] > SEOProStack_Hosting_Needs::CRON_LATE) {
            $text = sprintf(
                /* translators: 1: DISABLE_WP_CRON, 2: event hook name, 3: how late, such as "2 hours". */
                __('%1$s is set, so a cron job on the server must run WordPress cron, but the scheduled event %2$s is %3$s late. Check that your host\'s control panel has a cron job that runs wp-cron.php (or wp cron event run --due-now) every few minutes, and that it works.', 'seoprostack'),
                'DISABLE_WP_CRON',
                $event['hook'],
                human_time_diff($event['time'], time())
            );
            $type = $event['late'] > SEOProStack_Hosting_Needs::CRON_MISSED ? 'error' : 'warning';
        } else {
            $text = sprintf(
                /* translators: %s: DISABLE_WP_CRON */
                __('WordPress cron runs from a cron job on the server (%s is set): no scheduled event is more than 15 minutes late.', 'seoprostack'),
                'DISABLE_WP_CRON'
            );
            $type = 'success';
        }
        return wp_get_admin_notice(esc_html($text), array('id' => self::CRONTROL_NOTICE, 'type' => $type));
    }

    /**
     * Remove MainWP Child's Branding "Global footer" from the front end,
     * where it is printed after the theme's footer, outside any element.
     */
    public static function mainwp_no_front_end_footer() {
        global $wp_filter;
        if (!isset($wp_filter['wp_footer'])) {
            return;
        }
        foreach ($wp_filter['wp_footer']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && is_object($function[0]) && 'branding_global_footer' === $function[1]
                    && is_a($function[0], self::MAINWP_BRANDING)) {
                    remove_action('wp_footer', $function, $priority);
                }
            }
        }
    }

    /**
     * Give MainWP Child's Contact Support email the client's address as
     * Reply-To. MainWP sets only From, which a mail plugin that sends from
     * the site's own address (FluentSMTP's Force From Email) replaces, so a
     * reply, or a ticket a help desk makes from the email, would go to the
     * site instead of the client.
     *
     * @param mixed $headers Headers, a string with CRLF line ends.
     * @param mixed $email   The support address it is sent to.
     * @param mixed $from    The address the client entered.
     * @return mixed
     */
    public static function mainwp_support_reply_to($headers, $email = '', $from = '') {
        if (!is_string($headers) || preg_match('/^reply-to:/im', $headers)) {
            return $headers;
        }
        $address = sanitize_email((string) $from);
        if (!is_email($address)) {
            $user    = wp_get_current_user();
            $address = $user->exists() ? sanitize_email((string) $user->user_email) : '';
        }
        if (!is_email($address) || strtolower($address) === strtolower(trim((string) $email))) {
            return $headers;
        }
        return $headers . 'Reply-To: ' . $address . "\r\n";
    }

    /**
     * Note the theme's colour for a palette slot, before Kadence Blocks'
     * design tokens replace it.
     *
     * @param mixed $value  Colour the theme read.
     * @param mixed $subkey Slot, such as palette1.
     * @return mixed Unchanged.
     */
    public static function kadence_palette_before($value, $subkey = '') {
        self::$kadence_read = is_string($subkey) ? array($subkey, $value) : null;
        return $value;
    }

    /**
     * Give back the theme's colour when another palette than the active one
     * was asked for (Kadence Pro's dark mode) and Kadence Blocks replaced it
     * with the active palette's token colour.
     *
     * @param mixed $value  Colour after Kadence Blocks' filter.
     * @param mixed $subkey Slot, such as palette1.
     * @return mixed
     */
    public static function kadence_palette_after($value, $subkey = '') {
        $read               = self::$kadence_read;
        self::$kadence_read = null;
        if (null === $read || $read[0] !== $subkey || $read[1] === $value || !is_string($read[1]) || '' === $read[1]) {
            return $value;
        }
        list($name, $active) = self::kadence_active_palette();
        $asked               = self::kadence_asked_palette();
        if (null !== $asked) {
            return '' === $asked || $asked === $name ? $value : $read[1];
        }
        // Not read through the theme's palette_option(): tell the palette
        // by its colour. A colour both palettes share counts as the active one.
        if (!isset($active[$subkey])) {
            return $value;
        }
        $own = $active[$subkey];
        if (self::KADENCE_COMPLEMENT === $own) {
            // The theme gives the complement (not a hex colour) for the
            // marker; a hex colour came from another palette.
            return '#' === substr($read[1], 0, 1) ? $read[1] : $value;
        }
        return 0 === strcasecmp($own, $read[1]) ? $value : $read[1];
    }

    /**
     * The palette set the theme's palette_option() was asked for: its
     * second argument, which the theme does not pass to the filter. '' when
     * none was named (the active set), null when the read did not come
     * through palette_option().
     *
     * @return string|null
     */
    private static function kadence_asked_palette() {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- only for a colour Kadence Blocks changed, up to a few dozen per page.
        foreach (debug_backtrace(0, 8) as $frame) {
            if (isset($frame['class']) && 'palette_option' === $frame['function'] && 0 === strpos($frame['class'], 'Kadence\\')) {
                $set = isset($frame['args'][1]) ? $frame['args'][1] : null;
                // As the theme does: an empty value means the active set.
                return is_string($set) && !empty($set) ? $set : '';
            }
        }
        return null;
    }

    /**
     * The active Kadence palette: its name, the set the theme picks when
     * none is asked for (through its own kadence_active_palette filter), and
     * its stored colours by slot (palette1 … palette15). Without a stored
     * palette, the theme's defaults, as the theme and Kadence Blocks read
     * them.
     *
     * @return array{0:string,1:array<string, string>}
     */
    private static function kadence_active_palette() {
        $stored = get_option('kadence_global_palette');
        if (is_array($stored)) {
            // A site may filter the option into the decoded array.
            $stored = wp_json_encode($stored);
        }
        $key = is_string($stored) ? $stored : '';
        if ('' === $key && function_exists('Kadence\kadence')) {
            $theme = \Kadence\kadence();
            if (is_object($theme) && is_callable(array($theme, 'get_default_palette'))) {
                $defaults = call_user_func(array($theme, 'get_default_palette'));
                $key      = is_string($defaults) ? $defaults : '';
            }
        }
        if (!isset(self::$kadence_active[$key])) {
            self::$kadence_active[$key] = self::kadence_palette_sets($key);
        }
        $sets = self::$kadence_active[$key];
        $set  = apply_filters('kadence_active_palette', isset($sets['']['active']) ? $sets['']['active'] : 'palette'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the Kadence theme's own filter, applied as the theme does.
        $set  = is_string($set) ? $set : '';
        return array($set, '' !== $set && isset($sets[$set]) ? $sets[$set] : array());
    }

    /**
     * Each palette set's colours by slot, from the stored
     * kadence_global_palette value; the active set's name is under
     * ['']['active'].
     *
     * @param string $stored Stored JSON.
     * @return array<string, array<string, string>>
     */
    private static function kadence_palette_sets($stored) {
        $palette = '' === $stored ? null : json_decode($stored, true);
        $sets    = array('' => array('active' => 'palette'));
        if (!is_array($palette)) {
            return $sets;
        }
        foreach ($palette as $name => $items) {
            if ('active' === $name) {
                if (is_string($items) && '' !== $items) {
                    $sets['']['active'] = $items;
                }
                continue;
            }
            if (!is_string($name) || '' === $name || !is_array($items)) {
                continue;
            }
            $sets[$name] = array();
            foreach ($items as $item) {
                if (is_array($item) && isset($item['slug'], $item['color']) && is_string($item['slug']) && is_string($item['color'])) {
                    $sets[$name][$item['slug']] = $item['color'];
                }
            }
        }
        return $sets;
    }

    /**
     * Resolve secondary button palette references on the dark body, not the
     * light root where Kadence declares them. Literal colours stay unchanged.
     *
     * @return string
     */
    private static function kadence_secondary_button_css() {
        if (!function_exists('Kadence\kadence')) {
            return '';
        }
        $theme = \Kadence\kadence();
        if (!is_object($theme) || !is_callable(array($theme, 'sub_option'))) {
            return '';
        }
        $variables = array(
            'btn-sec'          => array('buttons_secondary_color', 'color'),
            'btn-sec-hover'    => array('buttons_secondary_color', 'hover'),
            'btn-sec-bg'       => array('buttons_secondary_background', 'color'),
            'btn-sec-bg-hover' => array('buttons_secondary_background', 'hover'),
        );
        $css = '';
        foreach ($variables as $variable => $option) {
            $value = call_user_func(array($theme, 'sub_option'), $option[0], $option[1]);
            if (is_string($value) && preg_match('/^palette([1-9]|1[0-5])$/D', $value, $match)) {
                $css .= '--global-palette-' . $variable . ':var(--global-palette' . $match[1] . ');';
            }
        }
        return '' === $css ? '' : 'body.color-switch-dark{' . $css . '}';
    }

    /**
     * Resolve Kadence Blocks' design token colours on the dark body, not the
     * light root where Kadence Blocks declares them: each palette primitive
     * becomes its palette variable, and every token declaration that reads
     * one, directly or through other tokens, is repeated as it is so it
     * resolves on the body. Shadows, and declarations a breakpoint changes,
     * stay on :root (the latter with their @media rules).
     *
     * @return string
     */
    private static function kadence_token_css() {
        if (!defined('KADENCE_BLOCKS_VERSION') || version_compare((string) KADENCE_BLOCKS_VERSION, self::KADENCE_TOKENS_FROM, '<')) {
            return '';
        }
        $after = wp_styles()->get_data(self::KADENCE_TOKENS_HANDLE, 'after');
        if (!is_array($after)) {
            return '';
        }
        $css = implode('', array_filter($after, 'is_string'));
        if (false === strpos($css, '--kb-token--primitive--color--')) {
            return '';
        }
        $root = self::kadence_token_declarations($css);
        $dark = array();
        foreach (self::KADENCE_TOKEN_SLOTS as $name => $slot) {
            if (isset($root[$name])) {
                $dark[$name] = 'var(--global-palette' . $slot . ')';
            }
        }
        if (!$dark) {
            return '';
        }
        $dark = self::expand_kadence_dark_tokens($root, $dark);
        $out  = '';
        foreach ($dark as $name => $value) {
            $out .= $name . ':' . $value . ';';
        }
        return 'body.color-switch-dark{' . $out . '}';
    }

    /**
     * Add Kadence design token declarations that transitively reference a dark-mode token.
     *
     * @param array<string, string> $root All :root token declarations.
     * @param array<string, string> $dark Seed dark-mode token declarations.
     * @return array<string, string>
     */
    private static function expand_kadence_dark_tokens(array $root, array $dark) {
        // Each pass adds the declarations that read one added before; tokens
        // form no cycles, so this ends after as many passes as the chain is long.
        do {
            $added = false;
            foreach ($root as $name => $value) {
                // Shadows stay dark: palette 3 turns light in dark mode.
                if (isset($dark[$name]) || false !== strpos($name, '--shadow') || !preg_match_all('/var\(\s*(--kb-token--[\w-]+)/', $value, $refs)) {
                    continue;
                }
                foreach ($refs[1] as $ref) {
                    if (isset($dark[$ref])) {
                        $dark[$name] = $value;
                        $added       = true;
                        break;
                    }
                }
            }
        } while ($added);
        return $dark;
    }

    /**
     * Kadence Blocks' design token declarations on :root outside @media
     * rules, name => value, without those a breakpoint redeclares or whose
     * value could end the style.
     *
     * @param string $css Kadence Blocks' global variables CSS.
     * @return array<string, string>
     */
    private static function kadence_token_declarations($css) {
        $responsive = array();
        // An @media rule holding rules: Kadence Blocks redeclares tokens per breakpoint this way.
        if (preg_match_all('/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*\s*\}/', $css, $media)) {
            foreach ($media[0] as $rule) {
                if (preg_match_all('/(--kb-token--[\w-]+)\s*:/', $rule, $names)) {
                    $responsive += array_fill_keys($names[1], true);
                }
            }
            $css = str_replace($media[0], '', $css);
        }
        $root = array();
        if (!preg_match_all('/' . preg_quote(self::KADENCE_TOKENS_SCOPE, '/') . '\s*\{([^{}]*)\}/', $css, $blocks)) {
            return $root;
        }
        foreach ($blocks[1] as $block) {
            foreach (explode(';', $block) as $declaration) {
                $parts = explode(':', $declaration, 2);
                $name  = trim($parts[0]);
                if (2 !== count($parts) || 0 !== strpos($name, '--kb-token--') || isset($responsive[$name])) {
                    continue;
                }
                $value = trim($parts[1]);
                if ('' !== $value && !preg_match('/[<>{}]/', $value)) {
                    $root[$name] = $value;
                }
            }
        }
        return $root;
    }

    /**
     * Print, first in the body, the style that turns CSS transitions off
     * while the palette changes (the switch-style toggle's knob keeps its
     * slide) and resolves palette-based colours on the dark body (secondary
     * buttons, Kadence Blocks' design tokens), and the script that applies
     * the visitor's saved palette before the page is drawn and holds
     * transitions while the palette changes. The
     * script decides as Kadence Pro's own init does (its cookie, then the
     * system setting when Kadence follows it), so that init finds nothing
     * left to change. Kadence Pro prints its own stylesheet as it enqueues
     * it, so the style has its own handle.
     */
    public static function kadence_dark_mode_script() {
        if (!wp_script_is(self::KADENCE_DARK_MODE, 'enqueued')) {
            return;
        }
        $on = 'html.' . self::KADENCE_SWITCHING;
        wp_register_style(self::KADENCE_SWITCHING, false, array(), SEOPROSTACK_VERSION);
        wp_add_inline_style(
            self::KADENCE_SWITCHING,
            $on . ' *,' . $on . ' *::before,' . $on . ' *::after{transition:none!important}'
            // The knob keeps its slide only for visitors who allow motion.
            . '@media (prefers-reduced-motion:no-preference){' . $on . ' .kcps-style-switch button.kadence-color-palette-toggle::after{transition:transform .5s ease!important}}'
            . self::kadence_secondary_button_css()
            . self::kadence_token_css()
        );
        wp_print_styles(self::KADENCE_SWITCHING);
        $script = <<<'JS'
(function (d, c, k) {
    var h = d.documentElement, b = d.body;
    if (!b || !c) { return; }
    function hold() {
        h.classList.add(k);
        requestAnimationFrame(function () { requestAnimationFrame(function () { h.classList.remove(k); }); });
    }
    // Capture phase: before Kadence's own listener on the toggle swaps the class.
    d.addEventListener('click', function (e) {
        if (e.target && e.target.closest && e.target.closest('.kadence-color-toggle')) { hold(); }
    }, true);
    var v = ('; ' + d.cookie).split('; ' + c.siteSlug + '-paletteCookie=');
    v = 2 === v.length ? v.pop().split(';').shift() : '';
    if ('dark' !== v && 'light' !== v) {
        v = c.auto && window.matchMedia ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : '';
    }
    var from = 'dark' === v ? 'color-switch-light' : 'color-switch-dark';
    if (!v || !b.classList.contains(from)) { return; }
    h.classList.add(k);
    b.classList.remove(from);
    b.classList.add('color-switch-' + v);
    if ('loading' === d.readyState) { d.addEventListener('DOMContentLoaded', hold); } else { hold(); }
})(document, window.kadenceDarkModeConfig, %s);
JS;
        wp_print_inline_script_tag(
            sprintf($script, wp_json_encode(self::KADENCE_SWITCHING)),
            array(
                'id'               => 'seoprostack-kadence-dark-mode',
                // Run now, as written: not delayed, deferred or combined by
                // LiteSpeed Cache, Flying Scripts or Cloudflare Rocket Loader.
                'data-no-optimize' => '1',
                'data-no-defer'    => '1',
                'data-cfasync'     => 'false',
            )
        );
    }

    /**
     * A REST request from a visitor who is not logged in, with a nonce
     * WordPress refused: answer it as one without a nonce (GitHub issue
     * #1573). Cached pages keep the nonce they were built with (Kadence
     * Blocks Pro's query loop sends kbp_query_loop_rest_endpoint.nonce as
     * X-WP-Nonce) for longer than its 12 to 24 hours: LiteSpeed Cache keeps
     * pages a week and Cloudflare a day. Core still checks a nonce sent by a
     * visitor with no login and answers 403 rest_cookie_invalid_nonce, so
     * filters and further pages failed on pages cached for over a day. A
     * nonce protects a logged-in user from forged requests; with nobody
     * logged in it protects nothing, and core answers the same request
     * without one as anonymous (rest_cookie_check_errors()). Logged-in users
     * keep the error.
     *
     * @param WP_Error|null|true $result Result so far.
     * @return WP_Error|null|true Unchanged, or true for that request.
     */
    public static function rest_anonymous_nonce($result) {
        if (!is_wp_error($result) || 'rest_cookie_invalid_nonce' !== $result->get_error_code() || is_user_logged_in()) {
            return $result;
        }
        // Core added it with the error; an anonymous answer needs none.
        remove_filter('rest_send_nocache_headers', '__return_true', 20);
        // As core does for a request without a nonce.
        wp_set_current_user(0);
        return true;
    }

    /**
     * Removing an attached file from a Fluent Forms upload field, by a visitor
     * who is not logged in, with a nonce WordPress refuses: give Fluent Forms
     * Pro's handler a fresh one (GitHub issue #1579). Cached pages keep the
     * file_delete_nonce they were built with for longer than it lasts, and
     * Fluent always checks it (Uploader::deleteFile(), checked with 6.2.15).
     * For a visitor with no login it protects nothing (every visitor gets
     * the same nonce, from any page with a form), and Fluent still checks
     * that the file belongs to the upload. Only runs on the action for
     * visitors who are not logged in, so logged-in users keep the check, and
     * not where visitors get nonces of their own (core's
     * nonce_user_logged_out, as a session plugin may set), where the nonce
     * does protect the visitor.
     */
    public static function fluentforms_file_delete_nonce() {
        $key = '_fluentform_file_delete_nonce';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only read here to see whether it is refused; Fluent Forms Pro checks it.
        $sent = isset($_REQUEST[$key]) && is_string($_REQUEST[$key]) ? sanitize_text_field(wp_unslash($_REQUEST[$key])) : '';
        if ('' === $sent || is_user_logged_in() || !function_exists('wpFluentForm') || false !== wp_verify_nonce($sent, 'fluentform_file_delete')) {
            return;
        }
        // The identity wp_verify_nonce() used for this visitor: 0 unless a
        // plugin gives visitors nonces of their own.
        if (0 !== (int) apply_filters('nonce_user_logged_out', 0, 'fluentform_file_delete')) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, read as wp_verify_nonce() reads it.
            return;
        }
        $fresh = wp_create_nonce('fluentform_file_delete');
        // Fluent's request object copies $_GET and $_POST when first made,
        // which may already have happened (admin_init runs before the
        // action), so set it there as well as in the superglobals.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- replacing a refused nonce, see above.
        if (isset($_GET[$key])) {
            $_GET[$key] = $fresh;
        }
        if (isset($_POST[$key])) {
            $_POST[$key] = $fresh;
        }
        $_REQUEST[$key] = $fresh;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
        $request = wpFluentForm('request');
        if (is_object($request) && method_exists($request, 'set')) {
            $request->set($key, $fresh);
        }
    }

    /**
     * Before a Kadence query block renders whose query has not run yet,
     * stand in a REST server holding only the query loop route
     * (SEOProStack_Kadence_Query_Server), so Kadence's rest_do_request() does
     * not boot the whole REST API. Not when a REST server is already running
     * (REST requests, or one another plugin started).
     *
     * @param string|null          $pre   Content another filter gave instead.
     * @param array<string, mixed> $block Block about to render.
     * @return string|null Unchanged.
     */
    public static function kadence_query_server($pre, $block) {
        global $wp_rest_server, $kbp_ql_id, $kb_query_rest_responses;
        // Cheapest first: this runs for every block on the page.
        if (null !== $pre || empty($kbp_ql_id) || !empty($wp_rest_server) || self::$kadence_query_dispatching
            || !isset($block['blockName']) || !is_string($block['blockName']) || 0 !== strpos($block['blockName'], 'kadence/query-')
            || !empty($kb_query_rest_responses[$kbp_ql_id]) || !class_exists(self::KADENCE_QUERY_CONTROLLER, false)) {
            return $pre;
        }
        // A newer release may change permissions or methods: use its full REST server until checked.
        if (!defined('KBP_VERSION') || version_compare((string) KBP_VERSION, self::KADENCE_QUERY_CHECKED, '>')) {
            return $pre;
        }
        $type       = get_post_type_object('kadence_query');
        $controller = $type ? $type->get_rest_controller() : null;
        if (null === $controller || !is_a($controller, self::KADENCE_QUERY_CONTROLLER) || !method_exists($controller, 'query') || !method_exists($controller, 'get_query_params')) {
            return $pre;
        }
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-kadence-query-server.php';
        $server = new SEOProStack_Kadence_Query_Server();
        // As Kadence Blocks Pro registers it (its register_routes()).
        $server->register_route(
            'wp/v2',
            self::KADENCE_QUERY_ROUTE,
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($controller, 'query'),
                    'permission_callback' => '__return_true',
                    'args'                => $controller->get_query_params(),
                ),
            )
        );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core's REST server global: rest_get_server() returns this until the dispatch starts or the block ends.
        $wp_rest_server = $server;
        return $pre;
    }

    /**
     * After each block: stop standing in for the REST server.
     *
     * @param string $content Block content.
     * @return string Unchanged.
     */
    public static function kadence_query_server_done($content) {
        self::kadence_query_server_off();
        return $content;
    }

    /**
     * Stop standing in for the REST server, so the next rest_get_server()
     * starts the full one.
     */
    public static function kadence_query_server_off() {
        if (isset($GLOBALS['wp_rest_server']) && $GLOBALS['wp_rest_server'] instanceof SEOProStack_Kadence_Query_Server) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core's REST server global, unset again as before the block.
            $GLOBALS['wp_rest_server'] = null;
        }
    }

    /**
     * Note whether the query loop's own server is dispatching, so blocks
     * Kadence renders inside its query do not stand in a server again.
     *
     * @param bool $on Whether it is.
     */
    public static function kadence_query_dispatching($on) {
        self::$kadence_query_dispatching = (bool) $on;
    }

    /**
     * Answer reads of the Kadence theme's mods with the value decoded once
     * per stored value, through the option's own filters, as get_option()
     * would. A changed stored value (a save, another site) is decoded again;
     * an option that is not autoloaded is left to WordPress.
     *
     * @param mixed  $pre    Value another filter gave, or false.
     * @param string $option Option name.
     * @return mixed
     */
    public static function kadence_theme_mods($pre, $option) {
        if (false !== $pre || wp_installing()) {
            return $pre;
        }
        $all = wp_load_alloptions();
        if (!isset($all[$option]) || !is_string($all[$option])) {
            return $pre;
        }
        $key = get_current_blog_id() . ':' . $option;
        if (!isset(self::$kadence_theme_mods[$key]) || self::$kadence_theme_mods[$key][0] !== $all[$option]) {
            $value = maybe_unserialize($all[$option]);
            if (!is_array($value)) {
                return $pre;
            }
            self::$kadence_theme_mods[$key] = array($all[$option], $value);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own option_{name} filter, which get_option() skips for a value from pre_option.
        return apply_filters("option_{$option}", self::$kadence_theme_mods[$key][1], $option);
    }

    /**
     * Leave out the local Google Fonts cache entries (WPTT's
     * downloaded_font_files: font address => file path) whose file path is
     * not in this install's wp-content folder (see the file docblock). WPTT
     * then stores this install's path for each font file that is there, or
     * downloads a missing one, instead of writing a server path into the
     * stylesheet. Read only while a stylesheet is made, so it costs nothing
     * on other requests.
     *
     * @param mixed $stored The stored cache.
     * @return mixed
     */
    public static function wptt_font_cache($stored) {
        if (!is_array($stored) || !$stored) {
            return $stored;
        }
        // With FTP or SSH file access WPTT's base path is the remote one.
        // WPTT has loaded wp-admin/includes/file.php and checked the method
        // (WP_Filesystem()) by the time it reads the cache.
        if (function_exists('get_filesystem_method') && 'direct' !== get_filesystem_method()) {
            return $stored;
        }
        $roots = array(trailingslashit(wp_normalize_path(WP_CONTENT_DIR)));
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPTT's own filter, read to match its base path.
        $base = apply_filters('wptt_get_local_fonts_base_path', WP_CONTENT_DIR);
        if (is_string($base) && '' !== $base) {
            $roots[] = trailingslashit(wp_normalize_path($base));
        }
        foreach ($stored as $url => $path) {
            $inside = false;
            foreach (is_string($path) ? $roots : array() as $root) {
                $inside = $inside || 0 === strpos(wp_normalize_path($path), $root);
            }
            if (!$inside) {
                unset($stored[$url]);
            }
        }
        return $stored;
    }

    /**
     * Fixes that must run before init, called as SEO Pro Stack loads.
     *
     * The setting is read from the stored option, with the network's value
     * when it applies one to every site (multisite):
     * SEOProStack_Settings::get() builds the settings schema, whose labels
     * are translated, and translations must not load before init.
     */
    public static function early() {
        $stored = get_option(SEOProStack_Settings::OPTION, array());
        $stored = array_merge(is_array($stored) ? $stored : array(), SEOProStack_Network_Settings::enforced());
        if (array_key_exists(self::KEY, $stored) && !$stored[self::KEY]) {
            return;
        }
        // Also catch post types registered before init, or before this plugin loaded.
        add_action('registered_post_type', array(__CLASS__, 'keep_do_not_allow_primitive'));
        self::keep_do_not_allow_primitive();
        // Tutor LMS Pro runs dbDelta() for its notifications table on
        // tutor_loaded, during plugins_loaded, before boot() on init.
        add_filter('dbdelta_create_queries', array(__CLASS__, 'dbdelta_same_choices'));
        if (!self::kadence_pro_clean_class_map()) {
            // Kadence Pro loads after SEO Pro Stack: network-activated SEO
            // Pro Stack with Kadence Pro active on the site only.
            add_action('plugin_loaded', array(__CLASS__, 'kadence_pro_loaded'));
            add_action('network_plugin_loaded', array(__CLASS__, 'kadence_pro_loaded'));
        }
    }

    /**
     * Keep WordPress's "nobody" capability out of the post type meta-cap map.
     * Post types still deny reading and editing through their own capabilities.
     */
    public static function keep_do_not_allow_primitive() {
        unset($GLOBALS['post_type_meta_caps']['do_not_allow']);
    }

    /**
     * A plugin file was loaded: clean Kadence Pro's class map once it is.
     *
     * @param string $file Full path of the plugin's main file.
     */
    public static function kadence_pro_loaded($file) {
        if (false !== strpos(wp_normalize_path((string) $file), '/' . dirname(self::KADENCE_PRO_VENDOR) . '/')) {
            self::kadence_pro_clean_class_map();
        }
    }

    /**
     * Drop the entries of Kadence Pro's Composer class map whose folder is
     * missing, so lookups go on to the autoloader of a plugin that has the
     * class instead of PHP warning about a missing file. Entries that exist
     * (its own classes and vendor-prefixed/) stay.
     *
     * @return bool Whether Kadence Pro's autoloader was found (and cleaned).
     */
    private static function kadence_pro_clean_class_map() {
        if (self::$kadence_pro_cleaned) {
            return true;
        }
        // Composer 2 lists its autoloaders. The ClassLoader class is shared,
        // and the first plugin to load one decides which copy every plugin
        // gets: a Composer 1 copy has no list (PHP throws Error).
        if (!class_exists('Composer\Autoload\ClassLoader', false)) {
            return false;
        }
        try {
            $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        } catch (\Error $e) {
            return false;
        }
        $vendor = wp_normalize_path(WP_PLUGIN_DIR) . '/' . self::KADENCE_PRO_VENDOR;
        $loader = null;
        foreach ($loaders as $dir => $registered) {
            if ($registered instanceof \Composer\Autoload\ClassLoader && wp_normalize_path((string) $dir) === $vendor) {
                $loader = $registered;
                break;
            }
        }
        if (null === $loader) {
            return false;
        }
        self::$kadence_pro_cleaned = true;

        // One check per folder (122 in 1.2.5) instead of one per class (354);
        // well under a millisecond.
        $folders = array();
        $missing = array();
        foreach ($loader->getClassMap() as $class => $path) {
            $folder = dirname((string) $path);
            if (!isset($folders[$folder])) {
                $folders[$folder] = is_dir($folder);
            }
            if (!$folders[$folder]) {
                $missing[] = $class;
            }
        }
        if ($missing) {
            // ClassLoader has no way to remove entries, so do it from inside.
            $drop = function (array $classes) {
                foreach ($classes as $class) {
                    unset($this->classMap[$class]);
                }
            };
            $bound = \Closure::bind($drop, $loader, get_class($loader));
            if ($bound) {
                $bound($missing);
            }
        }
        return true;
    }

    /**
     * Remove Tutor LMS Pro's current_screen closure, which deletes the
     * update_plugins transient and runs wp_update_plugins() on every load of
     * the Plugins screen. WordPress's own check on that screen (at most once
     * an hour) stays.
     */
    public static function tutor_pro_no_forced_check() {
        global $wp_filter;
        if (!isset($wp_filter['current_screen'])) {
            return;
        }
        foreach ($wp_filter['current_screen']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                if (!$callback['function'] instanceof Closure) {
                    continue;
                }
                $scope = (new ReflectionFunction($callback['function']))->getClosureScopeClass();
                if ($scope && self::TUTOR_PRO_UPDATER === $scope->getName()) {
                    remove_action('current_screen', $callback['function'], $priority);
                }
            }
        }
    }

    /**
     * Separate Tutor LMS's admin body classes from the preceding plugin's.
     * Tutor 4.1.3 appends its first class without a space. Wrap its callback
     * itself: an earlier filter at the same priority can remove a separator.
     */
    public static function tutor_admin_body_classes() {
        global $wp_filter;
        if (!isset($wp_filter['admin_body_class'])) {
            return;
        }
        foreach ($wp_filter['admin_body_class']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (!is_array($function) || !isset($function[0], $function[1])
                    || !is_object($function[0]) || !is_a($function[0], 'TUTOR\Assets')
                    || 'add_identifier_class_to_body' !== $function[1] || !is_callable($function)) {
                    continue;
                }
                remove_filter('admin_body_class', $function, $priority);
                add_filter('admin_body_class', static function ($classes) use ($function) {
                    return call_user_func($function, is_string($classes) ? rtrim($classes) . ' ' : $classes);
                }, $priority);
            }
        }
    }

    /**
     * Whether a request is Comment Goblin's update check.
     *
     * @param mixed $url Request address.
     * @return bool
     */
    private static function is_cg_update_check($url) {
        return defined('CG_API_BASE') && is_string(CG_API_BASE) && is_string($url)
            && 0 === strpos($url, CG_API_BASE . 'plugin-details');
    }

    /**
     * While Comment Goblin's update server is known to fail, answer its
     * update check with the error it already handles, without waiting.
     *
     * @param false|array|WP_Error $pre  Answer from an earlier filter.
     * @param array                $args Request arguments.
     * @param string               $url  Request address.
     * @return false|array|WP_Error
     */
    public static function cg_skip_failed($pre, $args, $url) {
        if (false !== $pre || !self::is_cg_update_check($url) || !get_site_transient(self::CG_FAILED)) {
            return $pre;
        }
        return new WP_Error(
            'http_request_failed',
            __('Comment Goblin’s update server failed recently. SEO Pro Stack waits 12 hours before asking it again.', 'seoprostack'),
            array('seoprostack' => 'comment_goblin')
        );
    }

    /**
     * Note a failed Comment Goblin update check, which Comment Goblin does
     * not keep, so it is not asked again on every read of update_plugins.
     * Answers from pre_http_request filters, this fix's included, do not
     * reach http_api_debug.
     *
     * @param array|WP_Error $response Answer.
     * @param string         $context  "response".
     * @param string         $class    Transport.
     * @param array          $args     Request arguments.
     * @param string         $url      Request address.
     */
    public static function cg_note_failure($response, $context, $class, $args, $url) {
        if ('response' !== $context || !self::is_cg_update_check($url)) {
            return;
        }
        if (!is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response) && '' !== wp_remote_retrieve_body($response)) {
            return;
        }
        set_site_transient(self::CG_FAILED, 1, 12 * HOUR_IN_SECONDS);
    }

    /**
     * Tutor LMS's CREATE TABLE statements: foreign key names another table
     * already has get this site's table prefix, and the users table is the
     * network's.
     *
     * @param array $queries CREATE TABLE statements by table name.
     * @return array
     */
    public static function tutor_create_queries($queries) {
        global $wpdb;
        $own   = $wpdb->prefix . 'tutor_';
        $taken = null;
        foreach ($queries as $table => $query) {
            if (!is_string($table) || !is_string($query) || 0 !== strpos($table, $own)) {
                continue;
            }
            if ($wpdb->users !== $wpdb->prefix . 'users') {
                $query = (string) preg_replace('/(REFERENCES\s+`?)' . preg_quote($wpdb->prefix . 'users', '/') . '(`?\s*\()/i', '${1}' . $wpdb->users . '${2}', $query);
            }
            if (preg_match_all('/CONSTRAINT\s+`?(\w+)`?\s+FOREIGN\s+KEY/i', $query, $names)) {
                if (null === $taken) {
                    $taken = array();
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- names of existing foreign keys, read only while a table is being created.
                    foreach ((array) $wpdb->get_results('SELECT CONSTRAINT_NAME, TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()') as $row) {
                        $taken[strtolower($row->CONSTRAINT_NAME)] = $row->TABLE_NAME;
                    }
                }
                foreach ($names[1] as $name) {
                    $holder = isset($taken[strtolower($name)]) ? $taken[strtolower($name)] : null;
                    if (null !== $holder && 0 !== strcasecmp($holder, $table) && 0 !== stripos($name, $wpdb->prefix)) {
                        $query = (string) preg_replace('/(CONSTRAINT\s+`?)' . preg_quote($name, '/') . '\b/i', '${1}' . $wpdb->prefix . $name, $query);
                    }
                }
            }
            $queries[$table] = $query;
        }
        return $queries;
    }

    /**
     * CREATE TABLE statements for tables that exist: leave out each enum or
     * set column whose choices have capitals and that the table already has
     * exactly as written, which dbDelta() (WordPress 6.9 and later) compares
     * in lower case and so would alter on every call. dbDelta() leaves the
     * columns a statement does not list as they are; any real difference
     * keeps the line, and new tables are created as written.
     *
     * @param array $queries CREATE TABLE statements by table name.
     * @return array
     */
    public static function dbdelta_same_choices($queries) {
        global $wpdb;
        if (!is_array($queries)) {
            return $queries;
        }
        foreach ($queries as $table => $query) {
            if (!is_string($table) || !is_string($query) || !preg_match('/^[A-Za-z0-9_$]+$/', $table)
                || !preg_match('/\b(?i:enum|set)\s*\([^)]*[A-Z]/', $query)) {
                continue;
            }
            $suppressed = $wpdb->suppress_errors(true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- dbDelta() reads the same, just before.
            $columns = $wpdb->get_results($wpdb->prepare('DESCRIBE %i', $table));
            $wpdb->suppress_errors($suppressed);
            if (!$columns) {
                continue;
            }
            $have = array();
            foreach ($columns as $column) {
                $have[strtolower((string) $column->Field)] = $column;
            }
            $lines = explode("\n", $query);
            $kept  = array();
            foreach ($lines as $line) {
                if (self::same_choices_column($line, $have)) {
                    continue;
                }
                $kept[] = $line;
            }
            if (count($kept) !== count($lines)) {
                $queries[$table] = implode("\n", $kept);
            }
        }
        return $queries;
    }

    /**
     * Whether a CREATE TABLE line is an enum or set column with capitals in
     * its choices that the table already has exactly: same type, byte for
     * byte, and the same NULL or NOT NULL, with nothing else set. Lines
     * without a comma at the end are kept, so the statement stays valid.
     *
     * @param string               $line One line of the statement.
     * @param array<string,\stdClass> $have The table's columns (DESCRIBE rows), by lower-case name.
     * @return bool
     */
    private static function same_choices_column($line, array $have) {
        if (!preg_match("/^\\s*`?(\\w+)`?\\s+((?:enum|set)\\((?:[^()']|'(?:[^'\\\\]|\\\\.|'')*')*\\))(?:\\s+(NOT\\s+NULL|NULL))?\\s*,\\s*$/i", $line, $match)) {
            return false;
        }
        $type = $match[2];
        if (strtolower($type) === $type || !isset($have[strtolower($match[1])])) {
            return false;
        }
        $column   = $have[strtolower($match[1])];
        $not_null = isset($match[3]) && 0 === stripos($match[3], 'NOT');
        return $type === (string) $column->Type && ($not_null ? 'NO' : 'YES') === (string) $column->Null;
    }

    /**
     * Admin screens of a site where Tutor LMS is installed but its order
     * tables are missing: run Tutor's own installer, which now succeeds.
     */
    public static function tutor_repair_tables() {
        global $wpdb;
        if (!is_callable(array('TUTOR\Tutor', 'create_database')) || !get_option('tutor_version') || get_transient(self::TUTOR_RETRY)) {
            return;
        }
        if (self::tutor_has_order_items()) {
            return;
        }
        $suppressed = $wpdb->suppress_errors(true);
        call_user_func(array('TUTOR\Tutor', 'create_database'));
        $wpdb->suppress_errors($suppressed);
        if (!self::tutor_has_order_items()) {
            set_transient(self::TUTOR_RETRY, 1, DAY_IN_SECONDS);
        }
    }

    /**
     * Whether this site has Tutor's tutor_order_items table (asks the
     * database each time).
     *
     * @phpstan-impure
     * @return bool
     */
    private static function tutor_has_order_items() {
        global $wpdb;
        $table = $wpdb->prefix . 'tutor_order_items';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- whether Tutor's table exists.
        return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }

    /**
     * The "no update" reply to a Themeum updater (Tutor LMS Pro, Tutor LMS
     * Certificate Builder), completed with the installed version so the
     * updater does not read missing details.
     *
     * @param mixed  $response HTTP response (false from pre_http_request when no filter answered).
     * @param array  $args     Request arguments.
     * @param string $url      Request address.
     * @return mixed
     */
    public static function themeum_no_update($response, $args, $url) {
        if (!is_array($response) || !isset($response['body']) || !is_string($response['body'])
            || !is_string($url) || !preg_match('#/themeum-products/v1/(plugin-update-status|check-update)/?$#', $url)) {
            return $response;
        }
        $product = self::themeum_request_product($args);
        if (null === $product) {
            return $response;
        }
        list($name, $constant) = $product;
        $data = json_decode($response['body']);
        if (!self::themeum_missing_version($data)) {
            return $response;
        }
        $data->body_response = (object) array_merge(
            array(
                'plugin_name'       => $name,
                'version'           => (string) constant($constant),
                'download_url'      => '',
                'tested_wp_version' => '',
                'url'               => '',
                'updated_at'        => '',
                'change_log'        => '',
            ),
            (array) $data->body_response
        );
        $response['body'] = (string) wp_json_encode($data);
        return $response;
    }

    /**
     * Resolve the installed Themeum product metadata from an updater request.
     *
     * @param array $args Request arguments.
     * @return array{0: string, 1: string}|null
     */
    private static function themeum_request_product($args) {
        $body = isset($args['body']) ? $args['body'] : array();
        if (is_string($body)) {
            parse_str($body, $body);
        }
        $slug = is_array($body) && isset($body['product_slug']) ? strtolower((string) $body['product_slug']) : '';
        if (!isset(self::THEMEUM_PRODUCTS[$slug]) || !defined(self::THEMEUM_PRODUCTS[$slug][1])) {
            return null;
        }
        return self::THEMEUM_PRODUCTS[$slug];
    }

    /**
     * Whether a decoded Themeum updater response is a 200 payload missing its version field.
     *
     * @param mixed $data Decoded JSON body.
     * @return bool
     */
    private static function themeum_missing_version($data) {
        return is_object($data) && isset($data->status) && 200 === (int) $data->status
            && isset($data->body_response) && !isset($data->body_response->version)
            && (is_object($data->body_response) || array() === $data->body_response);
    }

    /**
     * Plugins screen: skip a Merkulove plugin's product information request
     * while its cached answer (kept for a day) is there.
     */
    public static function unity_skip_request() {
        global $wp_filter;
        if (!isset($wp_filter['load-plugins.php'])) {
            return;
        }
        foreach ($wp_filter['load-plugins.php']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (!is_array($function) || !is_object($function[0]) || 'load_plugins' !== $function[1]
                    || !preg_match(self::UNITY, get_class($function[0]), $match) || 'UnityActions' !== $match[2]) {
                    continue;
                }
                $item = 'Merkulove\\' . $match[1] . '\\Unity\\EnvatoItem';
                if (is_callable(array($item, 'plugin_info')) && call_user_func(array($item, 'plugin_info'))) {
                    remove_action('load-plugins.php', $function, $priority);
                }
            }
        }
    }

    /**
     * Remove the admin notice a Merkulove plugin adds when its product
     * information request fails: it throws an exception, which stops the
     * screen. The plugin logs the failure itself.
     */
    public static function unity_drop_throwing_notice() {
        global $wp_filter;
        if (!isset($wp_filter['admin_notices'])) {
            return;
        }
        foreach ($wp_filter['admin_notices']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                if (!$callback['function'] instanceof Closure) {
                    continue;
                }
                $scope = (new ReflectionFunction($callback['function']))->getClosureScopeClass();
                if ($scope && preg_match(self::UNITY, $scope->getName(), $match) && 'EnvatoItem' === $match[2]) {
                    remove_action('admin_notices', $callback['function'], $priority);
                }
            }
        }
    }

    /**
     * Readabler's Design tab settings get its own default for each one not
     * saved. Readabler collects those defaults only when its settings
     * already say the feature or its profile is on, which they do not while
     * its General tab was never saved. It then prints empty styles (no
     * outline for Cognitive Disability Mode's titles and links) and a
     * reading mask height of 0 (a mask over the whole page). A saved value
     * is never replaced (an empty one only prints invalid styles, so it
     * counts as not saved), and nothing is stored.
     *
     * @param mixed $value The saved settings, or false when none are saved.
     * @return mixed
     */
    public static function readabler_design_defaults($value) {
        if (false === $value || '' === $value) {
            $value = array();
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach (self::READABLER_DESIGN_DEFAULTS as $key => $default) {
            if (!isset($value[$key]) || '' === $value[$key]) {
                $value[$key] = $default;
            }
        }
        return $value;
    }

    /**
     * Freesoul or its PRO add-on was deactivated. Core saves the list of
     * active plugins after this hook, so the other one is deactivated at
     * the end of the request.
     *
     * @param string $file         Plugin file.
     * @param bool   $network_wide Deactivated for the whole network.
     */
    public static function fdp_deactivated($file, $network_wide = false) {
        if (self::$fdp_finishing || !in_array($file, self::FDP, true)) {
            return;
        }
        if (!self::$fdp_scopes) {
            add_action('shutdown', array(__CLASS__, 'fdp_finish'), 0);
        }
        self::$fdp_scopes[$network_wide ? 'network' : 'site'] = true;
    }

    /**
     * End of a request that deactivated Freesoul or PRO: deactivate both in
     * the same place, then remove the must-use file if nothing uses it.
     */
    public static function fdp_finish() {
        if (!function_exists('deactivate_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        self::$fdp_finishing = true;
        if (!empty(self::$fdp_scopes['network']) && is_multisite()) {
            $left = array_values(array_filter(self::FDP, 'is_plugin_active_for_network'));
            if ($left) {
                deactivate_plugins($left, false, true);
            }
        }
        if (!empty(self::$fdp_scopes['site'])) {
            self::load_plugin_state();
            $left = array_values(array_intersect(self::FDP, SEOProStack_Replaced_Plugins::stored_plugins()));
            if ($left) {
                deactivate_plugins($left);
            }
            // Freesoul guards saves of the list, so make sure they are saved.
            foreach (self::FDP as $file) {
                SEOProStack_Replaced_Plugins::save_plugin_state($file, false);
            }
        }
        self::$fdp_finishing = false;
        self::$fdp_scopes    = array();
        self::fdp_remove_mu();
    }

    /**
     * Freesoul or PRO deleted: remove the must-use file if nothing uses it.
     *
     * @param string $file    Plugin file.
     * @param bool   $deleted Whether the files were deleted.
     */
    public static function fdp_deleted($file, $deleted) {
        if ($deleted && in_array($file, self::FDP, true)) {
            self::fdp_remove_mu();
        }
    }

    /**
     * Delete Freesoul's must-use file when neither Freesoul plugin is active
     * anywhere on the install. Only a file that says it is Freesoul's.
     */
    public static function fdp_remove_mu() {
        $path = WPMU_PLUGIN_DIR . '/' . self::FDP_MU;
        if (!is_file($path) || (!current_user_can('activate_plugins') && !(defined('WP_CLI') && WP_CLI))) {
            return;
        }
        $head = (string) file_get_contents($path, false, null, 0, 1024); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file's header.
        if (false === stripos($head, 'freesoul deactivate plugins') || self::fdp_in_use()) {
            return;
        }
        wp_delete_file($path);
    }

    /**
     * Whether Freesoul or PRO is active on this site, for the network, or on
     * any site of the network, as stored (not as filtered for this request).
     * A listed plugin whose files were deleted is not in use: WordPress never
     * loads it (GitHub issue #521).
     *
     * @return bool
     */
    private static function fdp_in_use() {
        $installed = array_values(array_filter(self::FDP, array(__CLASS__, 'plugin_installed')));
        if (!$installed) {
            return false;
        }
        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        self::load_plugin_state();
        if (!is_multisite()) {
            return (bool) array_intersect($installed, SEOProStack_Replaced_Plugins::stored_plugins());
        }
        if (array_filter($installed, 'is_plugin_active_for_network')) {
            return true;
        }
        $sites = get_sites(array('fields' => 'ids', 'number' => self::FDP_MAX_SITES + 1));
        if (count($sites) > self::FDP_MAX_SITES) {
            return true;
        }
        foreach ($sites as $site_id) {
            switch_to_blog($site_id);
            $used = (bool) array_intersect($installed, SEOProStack_Replaced_Plugins::stored_plugins());
            restore_current_blog();
            if ($used) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reading and saving the stored list of active plugins past other
     * plugins' filters (admin requests load it already; WP-CLI does not).
     */
    private static function load_plugin_state() {
        if (!class_exists('SEOProStack_Replaced_Plugins')) {
            require_once SEOPROSTACK_DIR . 'admin/includes/class-replaced-plugins.php';
        }
    }

    /**
     * Rules that keep LiteSpeed running every request after its caller
     * hangs up, including pages, WordPress cron and Action Scheduler.
     *
     * @return string[]
     */
    public static function noabort_rules() {
        return array(
            '<IfModule LiteSpeed>',
            'RewriteEngine On',
            'RewriteRule .* - [E=noabort:1]',
            '</IfModule>',
        );
    }

    /**
     * Keep the noabort block in step with the switch and the server, from
     * the main site's admin screens (a network shares one .htaccess). Reads
     * one site option when nothing changed.
     */
    public static function noabort_maybe_sync() {
        if (is_multisite() && !is_main_site()) {
            return;
        }
        $rules = (self::enabled() && SEOProStack_Litespeed::is_server()) ? self::noabort_rules() : array();
        $want  = $rules ? md5(implode("\n", $rules)) : ''; // NOSONAR: a fingerprint to notice changes, not security; stored, so it stays md5.
        if ((string) get_site_option(self::NOABORT_SYNCED, '') === $want) {
            return;
        }
        // Retry on a later admin screen while the file cannot be written.
        if (self::noabort_write($rules)) {
            if ('' === $want) {
                delete_site_option(self::NOABORT_SYNCED);
            } else {
                update_site_option(self::NOABORT_SYNCED, $want);
            }
        }
    }

    /**
     * The site's root .htaccess (the network's on multisite).
     *
     * @return string
     */
    private static function noabort_file() {
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        return get_home_path() . '.htaccess';
    }

    /**
     * Write the block at the top of .htaccess, or remove it.
     *
     * @param string[] $rules Rules; empty removes the block.
     * @return bool Whether the file is as asked now.
     */
    private static function noabort_write(array $rules) {
        $file   = self::noabort_file();
        $exists = is_file($file);
        if (!$rules && !$exists) {
            return true;
        }
        $contents = $exists ? (string) file_get_contents($file) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        $begin    = '# BEGIN ' . self::NOABORT_MARKER;
        $end      = '# END ' . self::NOABORT_MARKER;
        $quoted   = preg_quote(self::NOABORT_MARKER, '/');
        $cleaned  = preg_replace('/# BEGIN ' . $quoted . '\r?\n.*?# END ' . $quoted . '[^\n]*(\n|$)\s*/s', '', $contents);
        if (null === $cleaned) {
            return false;
        }
        $block = $rules ? $begin . "\n" . implode("\n", $rules) . "\n" . $end . "\n\n" : '';
        $new   = $block . ltrim($cleaned, "\r\n");
        if ($new === $contents) {
            return true;
        }
        if (!($exists ? wp_is_writable($file) : wp_is_writable(dirname($file)))) {
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- as insert_with_markers(), which can only append a new block.
        return false !== file_put_contents($file, $new, LOCK_EX);
    }

    /**
     * Plugin deactivated: remove the noabort block, unless only a network's
     * subsite deactivated it (the network shares the file).
     *
     * @param bool $network_wide Deactivated for the whole network.
     */
    public static function deactivate($network_wide = false) {
        if (!is_multisite() || $network_wide || is_main_site()) {
            if (self::noabort_write(array())) {
                delete_site_option(self::NOABORT_SYNCED);
            }
        }
        SEOProStack_Tutor_Push_Worker::deactivate($network_wide);
    }

    /**
     * Lasso Lite's site ID, taken from the saved server reply when Lasso
     * Lite saved the reply instead of the ID.
     *
     * @param mixed $site_id Site ID as Lasso Lite read it ('' when unusable).
     * @return mixed
     */
    public static function lasso_site_id($site_id) {
        if ('' !== $site_id) {
            return $site_id;
        }
        $settings = get_option('lassolite_settings');
        $saved    = is_array($settings) && isset($settings['site_id']) ? $settings['site_id'] : null;
        if (is_object($saved)) {
            $saved = get_object_vars($saved);
        }
        if (is_array($saved) && isset($saved['site_id']) && is_string($saved['site_id'])
            && preg_match('/^[a-f0-9]{32}$/i', $saved['site_id'])) {
            return strtolower($saved['site_id']);
        }
        return $site_id;
    }
}
