<?php
/**
 * WebP and AVIF images.
 *
 * A smaller WebP and/or AVIF copy of every JPEG and PNG picture (and an AVIF
 * copy of WebP pictures) in the Media Library, and of every size of it, is
 * saved next to the file as `photo.jpg.webp` / `photo.jpg.avif`. Browsers
 * that accept those formats get the copy instead, at the same address:
 * - on Apache and LiteSpeed through rules in the uploads folder's .htaccess
 *   (on multisite one block for the network, since every site's uploads are
 *   below the main site's);
 * - on Nginx through a few configuration lines shown on the settings card.
 * Pages, the editors and the Media Library keep the original addresses, so
 * nothing else changes and switching off needs no clean-up.
 *
 * Copies at their own addresses (GitHub issue #779) instead wraps pictures
 * in posts, pages, rendered blocks and attachment images (featured images,
 * logos) in a <picture> tag naming the copies, names them in image-set()
 * for Kadence Blocks' background pictures (GH#1204), and the rules only
 * give the copies their types. Every address then always sends one file, so CDNs
 * that ignore "Vary: Accept" can cache pictures without the private header.
 *
 * Pictures are converted in the background with WP-Cron: new uploads, edited
 * and replaced pictures, and every existing picture, newest first. When
 * pictures wait with no batch to convert them, a daily look starts one
 * (GH#1396). A copy is
 * only kept when it is smaller than its original. Animated pictures are left
 * alone. Copies CompressX made (in wp-content/compressx-nextgen) are moved
 * next to the pictures instead of being made again, so they keep working
 * after CompressX is deleted.
 *
 * Replaces "CompressX" and imports its settings.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 * @since 0.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SEOProStack_Nextgen_Images extends SEOProStack_Feature {

    const KEY = 'nextgen_images';

    /** Post meta: what was made for an attachment (sizes, for the details). */
    const META = '_seoprostack_nextgen';

    /** Post meta: formats an attachment was converted for. Missing or different = waiting. */
    const DONE = '_seoprostack_nextgen_done';

    /** Post meta: changes with every metadata save, so a conversion that read older sizes is not recorded. */
    const GENERATION = '_seoprostack_nextgen_generation';

    /** WP-Cron hook for background batches. */
    const HOOK = 'seoprostack_nextgen_batch';

    /** Option prefix of the background batch's runner slots (1 to runners()). */
    const SLOT = 'seoprostack_nextgen_slot_';

    /** Option prefix: a batch converts this attachment now (a lease row, so only one does). */
    const CLAIM = 'seoprostack_nextgen_claim_';

    /** Network (site) option: sites using the rules, and the rules' status. */
    const RULES = 'seoprostack_nextgen_rules';

    /** Site transient: the Imagick version that listed AVIF but could not write it. */
    const IMAGICK_AVIF_BROKEN = 'seoprostack_nextgen_imagick_avif_broken';

    /** Option: what this site last put in the rules, so syncing is free when nothing changed. */
    const SYNCED = 'seoprostack_nextgen_synced';

    /** Option: when this site last looked for pictures left waiting with no batch to convert them (GH#1396). */
    const RESTART = 'seoprostack_nextgen_restart';

    /** Transient: whether a test request got a copy, for the rules then in place. */
    const CHECK = 'seoprostack_nextgen_check';

    /** .htaccess marker. */
    const MARKER = 'SEO Pro Stack WebP and AVIF';

    const BULK = 'seoprostack_nextgen';

    /** Seconds a batch may run. */
    const BUDGET = 20;

    /** Copy formats: extension => MIME type. */
    const FORMATS = array(
        'avif' => 'image/avif',
        'webp' => 'image/webp',
    );

    /**
     * Content filters that render blocks, then run core's
     * wp_filter_content_tags, then pictures() (GH#1436): post content, block
     * widgets and Kadence Pro's Elements.
     */
    const CONTENT_FILTERS = array('the_content', 'widget_block_content', 'ktp_the_content');

    /**
     * Settings.
     *
     * @return array
     */
    public static function settings() {
        return array(
            self::KEY => array(
                'type'        => 'bool',
                'default'     => false,
                'tab'         => 'media',
                'label'       => __('WebP and AVIF images', 'seoprostack'),
                'description' => __('Save a smaller WebP and AVIF copy of every picture in the Media Library and send it to browsers that support it, at the same address. Originals are not changed. Pictures are converted in the background.', 'seoprostack'),
                'replaces'    => array('compressx' => 'CompressX'),
            ),
            'nextgen_webp' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Make WebP copies', 'seoprostack'),
                'description' => __('Every current browser can show WebP.', 'seoprostack'),
            ),
            'nextgen_webp_quality' => array(
                'type'        => 'int',
                'default'     => 90,
                'min'         => 10,
                'max'         => 100,
                'parent'      => self::KEY,
                'label'       => __('WebP quality', 'seoprostack'),
                'description' => __('90 keeps pictures sharp; lower makes smaller files. After a change, pictures are converted again in the background.', 'seoprostack'),
            ),
            'nextgen_avif' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Make AVIF copies', 'seoprostack'),
                'description' => self::avif_description(),
            ),
            'nextgen_avif_quality' => array(
                'type'        => 'int',
                'default'     => 70,
                'min'         => 10,
                'max'         => 100,
                'parent'      => self::KEY,
                'label'       => __('AVIF quality', 'seoprostack'),
                'description' => __('AVIF at 80 is about as sharp as WebP at 90 and a little smaller; at 70 it is a little softer and about a quarter smaller. A file’s AVIF copy is kept only when it is smaller than its WebP copy. After a change, pictures are converted again in the background.', 'seoprostack'),
            ),
            'nextgen_smart' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Quality by picture size', 'seoprostack'),
                'description' => __('Higher quality for small sizes such as thumbnails, where flaws show, and lower for large ones, which are usually shown smaller than they are: +15 below 200 pixels, −10 from 800, −20 from 2,000 (the longest side).', 'seoprostack'),
            ),
            'nextgen_png' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Convert PNG pictures', 'seoprostack'),
                'description' => __('Screenshots and graphics usually become much smaller too. Transparency is kept.', 'seoprostack'),
            ),
            'nextgen_private' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Keep pictures out of shared caches', 'seoprostack'),
                'description' => __('Stops CDNs that ignore “Vary: Accept”, such as Cloudflare’s free plan, from sending AVIF or WebP to browsers that cannot show them. Browsers still cache pictures. Turn off if your CDN handles “Vary: Accept”. Apache and LiteSpeed only. Not used with Copies at their own addresses.', 'seoprostack'),
            ),
            'nextgen_picture' => array(
                'type'        => 'bool',
                'default'     => false,
                'parent'      => self::KEY,
                'label'       => __('Copies at their own addresses', 'seoprostack'),
                'description' => __('Pages name each picture’s AVIF and WebP copy in a <picture> tag and the browser picks one, so every address always sends the same file and CDNs, Cloudflare’s free plan included, can cache every picture. Pictures in posts, pages, block widgets, block templates, Kadence Elements, featured images and logos, including cover block images, and Kadence Blocks’ row, column and slider backgrounds; other pictures set in CSS stay in their original format. Check pages afterwards: theme styles written for a picture’s direct parent may need changing.', 'seoprostack'),
            ),
        );
    }

    /**
     * AVIF description; on the settings screen it says whether this server
     * can make AVIF.
     *
     * @return string
     */
    private static function avif_description() {
        $text = __('Usually smaller than WebP, but slower to make. Needs WordPress 6.5 or later and server support. Media in cloud storage uploads these copies too and offers them in picture mode.', 'seoprostack');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen check only.
        if (is_admin() && isset($_GET['page']) && 'seoprostack' === $_GET['page']) {
            $text .= ' ' . (self::can_make('avif')
                ? __('This server can make them.', 'seoprostack')
                : __('This server cannot make them, so none are made.', 'seoprostack'));
        }
        return $text;
    }

    /**
     * Import CompressX's settings, and switch on while it is active. On
     * multisite CompressX keeps its settings on the main site.
     *
     * @param array $options      Stored settings.
     * @param int   $from_version Stored settings version.
     * @return array
     */
    public static function migrate(array $options, $from_version) {
        if (isset(self::active_plugins()['compressx'])) {
            $options = self::import_setting($options, self::KEY, true);
        }

        foreach (array('webp', 'avif') as $format) {
            $value = self::compressx_option('compressx_output_format_' . $format);
            if (null !== $value && '' !== $value && 'not init' !== $value) {
                $options = self::import_setting($options, 'nextgen_' . $format, (bool) $value);
            }
        }

        $options = self::import_compressx_quality($options);

        $general = self::compressx_option('compressx_general_settings');
        if (is_array($general)) {
            // CompressX excludes PNG per format; PNG is off only when both are.
            if (isset($general['exclude_png']) || isset($general['exclude_png_webp'])) {
                $options = self::import_setting($options, 'nextgen_png', empty($general['exclude_png']) || empty($general['exclude_png_webp']));
            }
            $options = self::import_setting($options, 'nextgen_private', empty($general['disable_cache_control']));
        }
        return $options;
    }

    /**
     * Import CompressX quality level settings into nextgen options.
     *
     * @param array $options Stored settings.
     * @return array
     */
    private static function import_compressx_quality(array $options) {
        $quality = self::compressx_option('compressx_quality');
        if (!is_array($quality) || empty($quality['quality'])) {
            return $options;
        }
        // CompressX's levels: WebP and AVIF quality.
        $levels = array(
            'lossless'    => array(99, 80),
            'lossy_minus' => array(90, 75),
            'lossy'       => array(80, 60),
            'lossy_plus'  => array(70, 50),
            'lossy_super' => array(60, 40),
        );
        $webp = 0;
        $avif = 0;
        if ('custom' === $quality['quality']) {
            $webp = isset($quality['quality_webp']) ? (int) $quality['quality_webp'] : 0;
            $avif = isset($quality['quality_avif']) ? (int) $quality['quality_avif'] : 0;
        } elseif (isset($levels[$quality['quality']])) {
            list($webp, $avif) = $levels[$quality['quality']];
        }
        if ($webp > 0) {
            $options = self::import_setting($options, 'nextgen_webp_quality', $webp);
        }
        if ($avif > 0) {
            $options = self::import_setting($options, 'nextgen_avif_quality', $avif);
        }
        return $options;
    }

    /**
     * A CompressX setting.
     *
     * @param string $name Option name.
     * @return mixed Null when not set.
     */
    public static function compressx_option($name) {
        if (is_multisite() && !is_main_site()) {
            return get_blog_option(get_main_site_id(), $name, null);
        }
        return get_option($name, null);
    }

    /**
     * Register hooks.
     */
    public static function boot() {
        add_action('seoprostack_setting_saved', array(__CLASS__, 'setting_saved'), 10, 2);
        add_action('seoprostack_setting_panel', array(__CLASS__, 'panel_status'), 10, 2);
        // Also when switched off or waiting: copies left from earlier must
        // never outlive or outdate their pictures. Both only check files.
        add_filter('wp_delete_file', array(__CLASS__, 'delete_copies'));
        add_filter('wp_update_attachment_metadata', array(__CLASS__, 'metadata_updated'), 20, 2);
        add_action('added_post_meta', array(__CLASS__, 'metadata_committed'), 10, 3);
        add_action('updated_post_meta', array(__CLASS__, 'metadata_committed'), 10, 3);
        if (is_admin()) {
            // Also when switched off, to take this site out of the rules
            // however the switch was turned off.
            add_action('admin_init', array(__CLASS__, 'maybe_sync_rules'));
            if (is_multisite()) {
                add_action('seoprostack_network_setting_panel', array(__CLASS__, 'network_panel'));
            }
        }

        if (!self::enabled()) {
            return;
        }

        add_action(self::HOOK, array(__CLASS__, 'run_batch'));
        if (is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            // After plugins and themes have added their image editors.
            add_action('wp_loaded', array(__CLASS__, 'maybe_restart'));
        }

        if (!is_admin() && SEOProStack_Settings::get('nextgen_picture')) {
            // After core's wp_filter_content_tags (12), so lazy loading and sizes are set.
            add_filter('the_content', array(__CLASS__, 'pictures'), 30);
            add_filter('widget_block_content', array(__CLASS__, 'pictures'), 30);
            // Featured images, logos and other attachment images in templates.
            add_filter('wp_get_attachment_image', array(__CLASS__, 'pictures'), 30);
            // Kadence Pro's Elements: after their wp_filter_content_tags (GH#1436).
            if (defined('KTP_VERSION')) {
                add_filter('ktp_the_content', array(__CLASS__, 'pictures'), 30);
            }
            // Also blocks outside those: template parts and other rendered blocks.
            // pictures() skips HTML without images and leaves existing pictures alone.
            add_filter('render_block', array(__CLASS__, 'rendered_block'), 30);
            // Kadence Blocks' background pictures (GH#1204): rows, columns
            // and slider slides, in the CSS Kadence prints and its styles;
            // Kadence Blocks Pro's Advanced Slider slides in its head CSS.
            if (defined('KADENCE_BLOCKS_VERSION')) {
                add_filter('kadence_blocks_row_slider_attrs', array(__CLASS__, 'kadence_attrs'), 20);
                add_filter('kadence_blocks_row_wrapper_args', array(__CLASS__, 'kadence_attrs'), 20);
                add_filter('render_block_kadence/rowlayout', array(__CLASS__, 'kadence_block_css'), 20);
                add_filter('render_block_kadence/column', array(__CLASS__, 'kadence_block_css'), 20);
                add_action('wp_print_styles', array(__CLASS__, 'kadence_head_css'));
            }
        }

        if (is_admin()) {
            add_filter('attachment_fields_to_edit', array(__CLASS__, 'attachment_field'), 20, 2);
            add_filter('bulk_actions-upload', array(__CLASS__, 'bulk_action'));
            add_filter('handle_bulk_actions-upload', array(__CLASS__, 'handle_bulk'), 10, 3);
            add_action('admin_notices', array(__CLASS__, 'notice'));
            add_filter('removable_query_args', array(__CLASS__, 'removable_query_args'));
        }

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('seoprostack convert-images', array(__CLASS__, 'cli'));
        }
    }

    /* --------------------------------------------------------------------- */
    /* Formats                                                                */
    /* --------------------------------------------------------------------- */

    /**
     * Whether this server's image editor can save a format.
     *
     * @param string $format webp or avif.
     * @return bool
     */
    public static function can_make($format) {
        static $can = array();
        if (!isset($can[$format])) {
            $can[$format] = isset(self::FORMATS[$format]) && wp_image_editor_supports(array('mime_type' => self::FORMATS[$format]));
        }
        // Imagick found unable to write AVIF counts only when GD can.
        if ('avif' === $format && $can[$format] && self::imagick_avif_broken()) {
            return function_exists('imageavif');
        }
        return $can[$format];
    }

    /**
     * Formats to make: chosen and possible.
     *
     * @return array<string,string> extension => MIME type
     */
    public static function formats() {
        $formats = array();
        foreach (self::FORMATS as $format => $mime) {
            if (SEOProStack_Settings::get('nextgen_' . $format) && self::can_make($format)) {
                $formats[$format] = $mime;
            }
        }
        return $formats;
    }

    /**
     * Source MIME types that get copies with the current settings.
     *
     * @return string[]
     */
    public static function source_types() {
        $formats = self::formats();
        if (!$formats) {
            return array();
        }
        $types = array('image/jpeg');
        if (SEOProStack_Settings::get('nextgen_png')) {
            $types[] = 'image/png';
        }
        if (isset($formats['avif'])) {
            $types[] = 'image/webp';
        }
        return $types;
    }

    /**
     * What an attachment is converted for: each format with its quality
     * settings. It changes when formats or quality change, so pictures are
     * looked at again; convert_attachment() makes again only the copies whose
     * quality changed.
     *
     * @return string
     */
    private static function signature() {
        $parts = array();
        foreach (array_keys(self::formats()) as $format) {
            $parts[] = $format . ':' . self::quality_key($format);
        }
        return implode(',', $parts);
    }

    /**
     * A format's quality settings, as kept with the copies: the quality, and
     * "s" when it is adjusted to picture size.
     *
     * @param string $format webp or avif.
     * @return string
     */
    private static function quality_key($format) {
        return (int) SEOProStack_Settings::get('nextgen_' . $format . '_quality') . (SEOProStack_Settings::get('nextgen_smart') ? 's' : '');
    }

    /**
     * AVIF encoder speed. This deliberately stays out of quality_key(): a
     * speed change affects conversion time, not whether an existing copy is
     * still usable.
     *
     * @return int
     */
    public static function avif_speed() {
        /**
         * Filters the AVIF encoder speed for next-generation image copies.
         *
         * @param int $speed libheif and GD speed, from 0 (slowest) to 9 (fastest).
         */
        $speed = apply_filters('seoprostack_nextgen_avif_speed', 7);
        return max(0, min(9, (int) $speed));
    }

    /**
     * Quality for one copy. With Quality by picture size on, small pictures
     * get more (flaws show in thumbnails) and large ones less (they are
     * usually shown smaller than they are), as CompressX's smart mode does.
     *
     * @param string $format webp or avif.
     * @param int    $width  Picture width.
     * @param int    $height Picture height.
     * @return int
     */
    public static function quality($format, $width, $height) {
        $quality = (int) SEOProStack_Settings::get('nextgen_' . $format . '_quality');
        $longest = max((int) $width, (int) $height);
        if (!SEOProStack_Settings::get('nextgen_smart') || $longest <= 0) {
            return $quality;
        }
        if ($longest < 200) {
            $quality += 15;
        } elseif ($longest >= 2000) {
            $quality -= 20;
        } elseif ($longest >= 800) {
            $quality -= 10;
        }
        return max(10, min(100, $quality));
    }

    /* --------------------------------------------------------------------- */
    /* Converting                                                             */
    /* --------------------------------------------------------------------- */

    /**
     * Make the copies of an attachment's file and every size of it.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $force         Make them again even when up to date.
     * @return array|WP_Error Record: files => [name => [format => bytes]]
     *                        (0 = not smaller, -1 = failed), sources => [name => bytes].
     *                        A skipped attachment's record says why instead:
     *                        skipped => not_image or missing (no file).
     *                        nextgen_changed: its sizes or file changed while
     *                        the copies were made; it waits to be converted again.
     */
    public static function convert_attachment($attachment_id, $force = false) {
        $attachment_id = (int) $attachment_id;
        $signature     = self::signature();
        // Media in cloud storage may have removed the local files: bring them back.
        $restored      = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::ensure_local($attachment_id) : true;
        if (is_wp_error($restored)) {
            return $restored;
        }
        // Read before the sizes, from the database: WordPress saves the
        // metadata after each size it makes, so another request may still be
        // adding sizes (a new upload, a regeneration, a watermark refresh).
        wp_cache_delete($attachment_id, 'post_meta');
        $generation    = (string) get_post_meta($attachment_id, self::GENERATION, true);
        $file          = get_attached_file($attachment_id);
        $types         = self::source_types();
        $previous      = get_post_meta($attachment_id, self::META, true);
        $previous      = is_array($previous) ? $previous : array();
        $source        = in_array(get_post_mime_type($attachment_id), $types, true);
        if (!$file || !is_file($file) || !$source) {
            // Skipped, not failed: conversion_failed() tells the two apart, so
            // the CompressX cleanup is not blocked, and queues a missing file
            // again once it is back. Copies made before are still listed.
            unset($previous['incomplete']);
            update_post_meta($attachment_id, self::META, array_merge(array('files' => array(), 'sources' => array()), $previous, array('skipped' => $source ? 'missing' : 'not_image')));
            update_post_meta($attachment_id, self::DONE, $signature);
            return new WP_Error('nextgen_not_image', __('Not a picture that gets WebP or AVIF copies.', 'seoprostack'));
        }

        $dir    = dirname($file);
        $record = array('files' => array(), 'sources' => array(), 'quality' => array());
        $redo   = self::redo_formats($previous, $record);
        // WebP first: a file's AVIF copy is kept only when it is smaller than
        // its WebP copy, as browsers that accept AVIF get it whenever it is
        // there (GH#1536).
        $formats = self::formats();
        if (isset($formats['webp'])) {
            $formats = array('webp' => $formats['webp']) + $formats;
        }
        $names = self::file_names($file, wp_get_attachment_metadata($attachment_id));
        self::convert_attachment_files($dir, $names, $types, $formats, $previous, $redo, $force, $record);
        if (!self::unchanged($attachment_id, $generation, $file, $names)) {
            // A record of older sizes would hide the newer ones' copies from
            // Media in cloud storage, which uploads only listed copies: they
            // would stay on the server, never used. Leave it waiting; the
            // next conversion keeps the copies made here (they are up to
            // date) and lists every size.
            if ($attachment_id > 0) {
                delete_post_meta($attachment_id, self::DONE);
            }
            if (self::enabled()) {
                self::schedule(5);
            }
            return new WP_Error('nextgen_changed', __('The picture changed while its copies were made, so it is converted again.', 'seoprostack'));
        }
        update_post_meta($attachment_id, self::META, $record);
        update_post_meta($attachment_id, self::DONE, $signature);
        do_action('seoprostack_media_files_changed', $attachment_id);
        // Files removed from this server while the copies were made: upload
        // and remove the copies with the rest (GitHub issue #1256).
        if (class_exists('SEOProStack_Media_Storage')) {
            SEOProStack_Media_Storage::heal_late_copies($attachment_id);
        }
        return $record;
    }

    /**
     * Record current quality keys and return which formats need reconversion.
     *
     * Formats whose copies were made with other quality settings are made
     * again; copies from before quality was kept (0.10.1 and earlier) were made
     * at WordPress's default quality and are made again too.
     *
     * @param array $previous Previous conversion record.
     * @param array $record   New conversion record (by reference).
     * @return array<string,bool>
     */
    private static function redo_formats(array $previous, array &$record) {
        $redo = array();
        foreach (array_keys(self::formats()) as $format) {
            $record['quality'][$format] = self::quality_key($format);
            $changed                    = isset($previous['quality'])
                ? isset($previous['quality'][$format]) && $previous['quality'][$format] !== $record['quality'][$format]
                : true;
            $redo[$format]              = !empty($previous['files']) && $changed;
        }
        return $redo;
    }

    /**
     * Convert each eligible file of an attachment into the configured formats.
     *
     * @param string              $dir      Attachment directory.
     * @param string[]            $names    File basenames.
     * @param string[]            $types    Supported source MIME types.
     * @param array<string,string> $formats Target format => MIME map.
     * @param array               $previous Previous conversion record.
     * @param array<string,bool>  $redo     Formats requiring reconversion.
     * @param bool                $force    Force reconversion.
     * @param array               $record   New conversion record (by reference).
     */
    private static function convert_attachment_files($dir, array $names, array $types, array $formats, array $previous, array $redo, $force, array &$record) {
        foreach ($names as $name) {
            $path = $dir . '/' . $name;
            $type = wp_check_filetype($name);
            if (!is_file($path) || !in_array($type['type'], $types, true) || self::is_animated($path, $type['type'])) {
                continue;
            }
            $bytes                    = (int) filesize($path);
            $record['sources'][$name] = $bytes;
            // Unchanged file whose copy was not smaller last time: not again.
            $same = !$force && isset($previous['sources'][$name]) && $previous['sources'][$name] === $bytes;
            self::convert_file_formats($path, $name, (string) $type['type'], $formats, $previous, $redo, $same, $force, $record);
        }
    }

    /**
     * Convert one source file into each enabled next-gen format.
     *
     * @param string              $path      Full path to source file.
     * @param string              $name      File basename.
     * @param string              $mime_type Source file MIME type.
     * @param array<string,string> $formats  Target format => MIME map.
     * @param array               $previous  Previous conversion record.
     * @param array<string,bool>  $redo      Formats requiring reconversion.
     * @param bool                $same      Whether the source file size is unchanged.
     * @param bool                $force     Force reconversion.
     * @param array               $record    New conversion record (by reference).
     */
    private static function convert_file_formats($path, $name, $mime_type, array $formats, array $previous, array $redo, $same, $force, array &$record) {
        foreach ($formats as $format => $mime) {
            if ($mime === $mime_type) {
                continue;
            }
            $made = (int) ($record['files'][$name]['webp'] ?? 0);
            $webp = 'avif' === $format && isset($formats['webp']) ? self::webp_bytes($path, $made) : 0;
            if (self::should_skip_unchanged_format($path, $name, $format, $made, $previous, $redo, $same)) {
                $record['files'][$name][$format] = 0;
                continue;
            }
            $record['files'][$name][$format] = self::convert_file($path, $format, $force || $redo[$format], $webp);
        }
    }

    /**
     * Whether a previously skipped format can stay skipped without reconversion.
     *
     * @param string              $path     Full path to source file.
     * @param string              $name     File basename.
     * @param string              $format   Target format key.
     * @param int                 $made     Newly generated WebP size in bytes.
     * @param array               $previous Previous conversion record.
     * @param array<string,bool>  $redo     Formats requiring reconversion.
     * @param bool                $same     Whether the source file size is unchanged.
     * @return bool
     */
    private static function should_skip_unchanged_format($path, $name, $format, $made, array $previous, array $redo, $same) {
        if (!$same || !empty($redo[$format])) {
            return false;
        }
        // An AVIF copy left out for its WebP copy is tried again when
        // that changes or is no longer made.
        if ('avif' === $format && $made !== (int) ($previous['files'][$name]['webp'] ?? 0)) {
            return false;
        }
        $prev_not_tiny = isset($previous['files'][$name][$format]) && 0 === $previous['files'][$name][$format];
        return $prev_not_tiny && !is_file($path . '.' . $format);
    }

    /**
     * Whether an attachment is as it was when its conversion began: no
     * metadata save since (each one changes the generation), the same file,
     * and the same sizes. Read from the database, not this request's cache.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string   $generation    Generation read before the sizes.
     * @param string   $file          Attached file then.
     * @param string[] $names         File names converted.
     * @return bool
     */
    private static function unchanged($attachment_id, $generation, $file, $names) {
        wp_cache_delete($attachment_id, 'post_meta');
        return (string) get_post_meta($attachment_id, self::GENERATION, true) === $generation
            && get_attached_file($attachment_id) === $file
            && self::file_names($file, wp_get_attachment_metadata($attachment_id)) === $names;
    }

    /**
     * Convert a converted picture again when up-to-date copies of its files
     * are on the server but its record does not list them: the record of a
     * conversion that read the sizes while they were being made (before
     * 1.3.115), or one from an older version that kept none. Media in cloud
     * storage uploads only listed copies, so these would stay on the server,
     * never used. Converting keeps them (they are up to date) and lists every
     * size; it then signals that the files changed. Its files must be local.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool Whether it was converted (its record changed).
     */
    public static function record_unlisted($attachment_id) {
        $attachment_id = (int) $attachment_id;
        $formats       = self::formats();
        $types         = self::source_types();
        $file          = get_attached_file($attachment_id);
        if (!$formats || !self::enabled() || !$file || !in_array(get_post_mime_type($attachment_id), $types, true) || get_post_meta($attachment_id, self::DONE, true) !== self::signature()) {
            return false;
        }
        $record = get_post_meta($attachment_id, self::META, true);
        $listed = is_array($record) && isset($record['files']) && is_array($record['files']) ? $record['files'] : array();
        $dir    = dirname($file);
        clearstatcache();
        foreach (self::file_names($file, wp_get_attachment_metadata($attachment_id)) as $name) {
            $path = $dir . '/' . $name;
            $type = wp_check_filetype($name);
            if (!in_array($type['type'], $types, true) || !is_file($path)) {
                continue;
            }
            if (self::has_unlisted_copy($path, $name, (string) $type['type'], $formats, $listed)) {
                return !is_wp_error(self::convert_attachment($attachment_id));
            }
        }
        return false;
    }

    /**
     * Whether a source file has an up-to-date next-gen copy not listed in meta.
     *
     * @param string              $path      Full path to source file.
     * @param string              $name      File basename.
     * @param string              $mime_type Source file MIME type.
     * @param array<string,string> $formats  Enabled format => MIME map.
     * @param array               $listed    Recorded files map from meta.
     * @return bool
     */
    private static function has_unlisted_copy($path, $name, $mime_type, array $formats, array $listed) {
        foreach ($formats as $format => $mime) {
            $copy = $path . '.' . $format;
            // Only what a conversion lists: not an animated picture's file
            // (never converted) nor a Media Library item of its own.
            if ($mime === $mime_type || isset($listed[$name][$format]) || !is_file($copy) || filemtime($copy) < filemtime($path)) {
                continue;
            }
            if (!self::is_animated($path, $mime_type) && !self::is_attachment_file($copy)) {
                return true;
            }
        }
        return false;
    }

    /**
     * File names of an attachment: the file, its sizes and the original
     * WordPress kept when it scaled or rotated it.
     *
     * @param string     $file Attached file.
     * @param array|bool $meta Attachment metadata.
     * @return string[]
     */
    private static function file_names($file, $meta) {
        $names = array(wp_basename($file));
        if (is_array($meta)) {
            if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
                foreach ($meta['sizes'] as $size) {
                    if (!empty($size['file'])) {
                        $names[] = wp_basename($size['file']);
                    }
                }
            }
            if (!empty($meta['original_image'])) {
                $names[] = wp_basename($meta['original_image']);
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Make one copy.
     *
     * @param string $path   Original file.
     * @param string $format webp or avif.
     * @param bool   $force  Make it again even when up to date.
     * @param int    $other  Bytes of the file's other copy that the copy must
     *                       also be smaller than (its WebP copy, for AVIF,
     *                       GH#1536); 0 for none.
     * @return int Bytes of the copy; 0 when not smaller; -1 when it failed
     *             (a copy that could not be removed too: it is still sent).
     */
    private static function convert_file($path, $format, $force, $other = 0) {
        $target = $path . '.' . $format;
        clearstatcache();
        $source_bytes = (int) filesize($path);
        // The size to beat: the original, or the other copy when smaller.
        // When pages name the copies, a copy already at its address is held
        // to the original only: cached pages may name it, and there is no
        // other file at that address for them (GH#1536).
        $limit = $source_bytes;
        if ($other > 0 && !(self::names_copies() && is_file($target))) {
            $limit = min($limit, (int) $other);
        }
        $kept = self::kept_copy($path, $target, $force, $limit);
        if (null !== $kept) {
            return $kept;
        }
        $temp = self::encode($path, $format);
        if (null === $temp) {
            return -1;
        }
        $bytes = (int) filesize($temp);
        if ($bytes <= 0 || $bytes >= $limit) {
            wp_delete_file($temp);
            return self::remove_copy($target) ? 0 : -1;
        }
        // Same folder; the temporary name is unique, so a failure is the
        // file system's and is left in the log.
        if (!rename($temp, $target)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same directory.
            wp_delete_file($temp);
            return -1;
        }
        return $bytes;
    }

    /**
     * A copy that is there already, or CompressX's, and stays.
     *
     * @param string $path   Original file.
     * @param string $target Where the copy goes.
     * @param bool   $force  Make it again even when up to date.
     * @param int    $limit  Bytes the copy must be smaller than.
     * @return int|null Bytes of the copy; 0 when an up-to-date copy is not
     *                  smaller (it is removed); -1 when the target is a
     *                  Media Library file of its own, or such a copy could
     *                  not be removed; null to make it.
     */
    private static function kept_copy($path, $target, $force, $limit) {
        $source_time = (int) filemtime($path);
        if (!is_file($target)) {
            $adopted = $force ? 0 : self::adopt_compressx_copy($path, $target, $limit, $source_time);
            return $adopted > 0 ? $adopted : null;
        }
        if (self::is_attachment_file($target)) {
            return -1;
        }
        if ($force || filemtime($target) < $source_time) {
            return null;
        }
        $have = (int) filesize($target);
        if ($have > 0 && $have < $limit) {
            return $have;
        }
        // Up to date but not smaller than the original or the other copy
        // (GH#1536).
        return self::remove_copy($target) ? 0 : -1;
    }

    /**
     * Remove a copy, if there is one. Whether none is left: a
     * wp_delete_file filter or the file system can keep it, and a copy left
     * is still sent, so it must not be recorded as absent.
     *
     * @param string $target Copy's path.
     * @return bool
     */
    private static function remove_copy($target) {
        clearstatcache(true, $target);
        if (!is_file($target)) {
            return true;
        }
        wp_delete_file($target);
        clearstatcache(true, $target);
        return !is_file($target);
    }

    /**
     * Bytes of a file's WebP copy, which its AVIF copy must beat: the one
     * just made, else one still there when making it failed (it is still
     * sent). 0 when it has none.
     *
     * @param string $path Original file.
     * @param int    $made What convert_file() returned for its WebP copy.
     * @return int
     */
    private static function webp_bytes($path, $made) {
        if ($made > 0) {
            return $made;
        }
        $copy = $path . '.webp';
        clearstatcache(true, $copy);
        return is_file($copy) ? (int) filesize($copy) : 0;
    }

    /**
     * Write a picture's copy in a format to a new file beside it.
     *
     * @param string $path   Original file.
     * @param string $format webp or avif.
     * @return string|null The new file's path; null when it failed.
     */
    private static function encode($path, $format) {
        $mime    = self::FORMATS[$format];
        $broken  = 'avif' === $format && self::imagick_avif_broken();
        $gd_avif = $broken && function_exists('imageavif');
        if ($broken && !$gd_avif) {
            // Known not to work here: do not try again.
            return null;
        }
        $editor = self::editor($path, $mime, $gd_avif);
        if (null === $editor) {
            return null;
        }
        $temp = self::save_copy($editor, $path, $format);
        if (null === $temp && 'avif' === $format && !$gd_avif && $editor instanceof WP_Image_Editor_Imagick) {
            // Imagick lists AVIF but cannot write it: remember that, and
            // make this copy with GD when it can.
            self::mark_imagick_avif_broken();
            if (function_exists('imageavif')) {
                $editor = self::editor($path, $mime, true);
                $temp   = null === $editor ? null : self::save_copy($editor, $path, $format);
            }
        }
        return $temp;
    }

    /**
     * Imagick's version string, empty without Imagick.
     *
     * @return string
     */
    private static function imagick_version() {
        if (!class_exists('Imagick')) {
            return '';
        }
        try {
            $version = Imagick::getVersion();
        } catch (\Throwable $error) {
            return '';
        }
        return (string) ($version['versionString'] ?? '');
    }

    /**
     * Whether Imagick was found unable to write AVIF, in this version.
     *
     * @return bool
     */
    private static function imagick_avif_broken() {
        $marked = get_site_transient(self::IMAGICK_AVIF_BROKEN);
        return is_string($marked) && '' !== $marked && self::imagick_version() === $marked;
    }

    /**
     * Remember that Imagick cannot write AVIF, for a day or until its
     * version changes.
     */
    private static function mark_imagick_avif_broken() {
        $version = self::imagick_version();
        if ('' !== $version) {
            set_site_transient(self::IMAGICK_AVIF_BROKEN, $version, DAY_IN_SECONDS);
        }
    }

    /**
     * Save an editor's picture as a copy to a new unique temporary file.
     *
     * @param WP_Image_Editor $editor Editor holding the picture.
     * @param string          $path   Original file.
     * @param string          $format webp or avif.
     * @return string|null The temporary file; null when it failed, leaving no file.
     */
    private static function save_copy($editor, $path, $format) {
        $mime    = self::FORMATS[$format];
        $size    = $editor->get_size();
        $quality = self::quality($format, (int) ($size['width'] ?? 0), (int) ($size['height'] ?? 0));
        // save() resets the quality to WordPress's default for the new
        // format (86 for WebP, 82 for AVIF) through this filter when it
        // converts, so set_quality() alone has no effect.
        $set_quality = function ($value, $type) use ($quality, $mime) {
            return $type === $mime ? $quality : $value;
        };
        add_filter('wp_editor_set_quality', $set_quality, PHP_INT_MAX, 2);
        $editor->set_quality($quality);

        // Unique, so a bulk action and a background batch on the same
        // picture do not write over each other's file.
        $temp = $path . '.sps-tmp' . wp_generate_password(6, false) . '.' . $format;
        try {
            $saved = $editor->save($temp, $mime);
        } catch (\Throwable $error) {
            $saved = new WP_Error('nextgen_save', $error->getMessage());
        }
        remove_filter('wp_editor_set_quality', $set_quality, PHP_INT_MAX);
        clearstatcache();
        if (!is_wp_error($saved) && !empty($saved['path']) && $saved['path'] === $temp && $saved['mime-type'] === $mime && is_file($temp) && filesize($temp) > 0) {
            return $temp;
        }
        // Another plugin may change the output format; a failed save can
        // leave an empty file. Never keep either.
        if (!is_wp_error($saved) && !empty($saved['path']) && $saved['path'] !== $temp && is_file($saved['path'])) {
            wp_delete_file($saved['path']);
        }
        if (is_file($temp)) {
            wp_delete_file($temp);
        }
        return null;
    }

    /**
     * WordPress's selected image editor for a picture, with AVIF-capable
     * variants, the picture turned upright.
     *
     * @param string $path Original file.
     * @param string $mime Type to write.
     * @param bool   $gd   Use only the GD editor.
     * @return WP_Image_Editor|null Null when it failed.
     */
    private static function editor($path, $mime, $gd = false) {
        $editors = function ($classes) use ($gd) {
            require_once SEOPROSTACK_DIR . 'includes/image-editors/class-seoprostack-nextgen-imagick.php';
            require_once SEOPROSTACK_DIR . 'includes/image-editors/class-seoprostack-nextgen-gd.php';
            if ($gd) {
                return array('SEOProStack_Nextgen_GD');
            }
            foreach ((array) $classes as $key => $class) {
                if ('WP_Image_Editor_Imagick' === $class) {
                    $classes[$key] = 'SEOProStack_Nextgen_Imagick';
                } elseif ('WP_Image_Editor_GD' === $class) {
                    $classes[$key] = 'SEOProStack_Nextgen_GD';
                }
            }
            return $classes;
        };
        // Use WordPress's selected editor, with AVIF-capable variants only for
        // this save. Other custom editor classes remain in their own order.
        add_filter('wp_image_editors', $editors, PHP_INT_MAX);
        $editor = wp_get_image_editor($path, array('output_mime_type' => $mime));
        remove_filter('wp_image_editors', $editors, PHP_INT_MAX);
        if (is_wp_error($editor)) {
            return null;
        }
        // Copies have no orientation tag, so turn the picture upright.
        $editor->maybe_exif_rotate();
        if ($editor instanceof WP_Image_Editor_GD && 'image/png' === wp_check_filetype($path)['type']) {
            // GD cannot write palette (8-bit) PNGs as WebP or AVIF; a
            // full-size crop copies the picture to full colour, keeping
            // transparency.
            $size = $editor->get_size();
            if (is_wp_error($editor->crop(0, 0, $size['width'], $size['height']))) {
                return null;
            }
        }
        return $editor;
    }

    /**
     * Move CompressX's copy of a file next to it, when it is up to date and
     * smaller. CompressX keeps copies in wp-content/compressx-nextgen, in the
     * same folders as below wp-content.
     *
     * @param string $path         Original file.
     * @param string $target       Where the copy goes.
     * @param int    $source_bytes Size to beat: the original's, or its other
     *                             copy's when smaller (GH#1536).
     * @param int    $source_time  Modification time of the original.
     * @return int Bytes of the copy; 0 when none was moved.
     */
    private static function adopt_compressx_copy($path, $target, $source_bytes, $source_time) {
        static $root = null;
        if (null === $root) {
            $content = untrailingslashit(wp_normalize_path(WP_CONTENT_DIR));
            $root    = is_dir($content . '/compressx-nextgen') ? $content : '';
        }
        $path = wp_normalize_path($path);
        if ('' === $root || 0 !== strpos($path, $root . '/')) {
            return 0;
        }
        $copy = $root . '/compressx-nextgen' . substr(wp_normalize_path($target), strlen($root));
        if (!is_file($copy)) {
            return 0;
        }
        $bytes = (int) filesize($copy);
        if ($bytes <= 0 || $bytes >= $source_bytes || filemtime($copy) < $source_time) {
            return 0;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- moving a file within wp-content.
        return @rename($copy, $target) ? $bytes : 0;
    }

    /**
     * Whether a picture is animated (animated WebP or PNG); a copy would
     * only keep the first frame.
     *
     * @param string $path File path.
     * @param string $mime MIME type.
     * @return bool
     */
    private static function is_animated($path, $mime) {
        if ('image/webp' !== $mime && 'image/png' !== $mime) {
            return false;
        }
        $head = (string) file_get_contents($path, false, null, 0, 'image/png' === $mime ? 4096 : 32); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        if ('image/webp' === $mime) {
            // Extended WebP with the animation flag.
            return strlen($head) > 20 && 'VP8X' === substr($head, 12, 4) && (ord($head[20]) & 0x02);
        }
        // APNG: an animation control chunk before the image data.
        $control = strpos($head, 'acTL');
        $data    = strpos($head, 'IDAT');
        return false !== $control && (false === $data || $control < $data);
    }

    /**
     * Whether a path is a Media Library item's main file.
     *
     * @param string $path File path.
     * @return bool
     */
    private static function is_attachment_file($path) {
        global $wpdb;
        $relative = _wp_relative_upload_path($path);
        if ($relative === $path) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- exact lookup, only when such a file exists.
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative));
    }

    /**
     * When an original is deleted, delete its copies too.
     *
     * @param string $file File being deleted.
     * @return string
     */
    public static function delete_copies($file) {
        if (is_string($file) && preg_match('/\.(jpe?g|png|webp)$/i', $file)) {
            foreach (array_keys(self::FORMATS) as $format) {
                $copy = $file . '.' . $format;
                if (is_file($copy) && !self::is_attachment_file($copy)) {
                    wp_delete_file($copy);
                }
            }
        }
        return $file;
    }

    /**
     * A picture was uploaded, edited, replaced or its sizes remade: delete
     * copies now older than their files (so the old picture is never sent)
     * and convert it again in the background.
     *
     * @param array $data          Metadata.
     * @param int   $attachment_id Attachment ID.
     * @return array
     */
    public static function metadata_updated($data, $attachment_id) {
        if (!is_array($data) || !in_array(get_post_mime_type($attachment_id), array('image/jpeg', 'image/png', 'image/webp'), true)) {
            return $data;
        }
        // A conversion running elsewhere read the sizes before this save:
        // convert_attachment() sees the change and does not record it. One
        // that starts between here and the save, which follows this filter,
        // is caught by its size check or, when it ends before the save, by
        // metadata_committed().
        update_post_meta($attachment_id, self::GENERATION, wp_generate_uuid4());
        $file = get_attached_file($attachment_id);
        if (!$file) {
            return $data;
        }
        clearstatcache();
        foreach (self::file_names($file, $data) as $name) {
            $path = dirname($file) . '/' . $name;
            if (!is_file($path)) {
                continue;
            }
            foreach (array_keys(self::FORMATS) as $format) {
                $copy = $path . '.' . $format;
                if (is_file($copy) && filemtime($copy) < filemtime($path) && !self::is_attachment_file($copy)) {
                    wp_delete_file($copy);
                }
            }
        }
        if ($attachment_id > 0 && '' !== (string) get_post_meta($attachment_id, self::DONE, true)) {
            delete_post_meta($attachment_id, self::DONE);
        }
        if (self::enabled()) {
            self::schedule(5);
        }
        return $data;
    }

    /**
     * The saved metadata is in the database: change the generation and clear
     * the converted mark again. A conversion that read the sizes before the
     * save and ended before it, after metadata_updated(), recorded them and
     * marked the picture converted; it now waits for the next conversion.
     *
     * @param int    $meta_id       Meta row ID.
     * @param int    $attachment_id Attachment ID.
     * @param string $key           Meta key.
     */
    public static function metadata_committed($meta_id, $attachment_id, $key) {
        if ('_wp_attachment_metadata' !== $key || !in_array(get_post_mime_type($attachment_id), array('image/jpeg', 'image/png', 'image/webp'), true)) {
            return;
        }
        update_post_meta($attachment_id, self::GENERATION, wp_generate_uuid4());
        if ($attachment_id > 0 && '' !== (string) get_post_meta($attachment_id, self::DONE, true)) {
            delete_post_meta($attachment_id, self::DONE);
        }
    }

    /* --------------------------------------------------------------------- */
    /* Background batches                                                     */
    /* --------------------------------------------------------------------- */

    /**
     * Schedule a batch unless one is due.
     *
     * @param int $delay Seconds from now.
     */
    public static function schedule($delay = 0) {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time() + (int) $delay, self::HOOK);
        }
    }

    /**
     * Values for the three "p.post_mime_type IN (%s, %s, %s)" placeholders:
     * source_types() has one to three types, so the first is repeated. The
     * queries stay fixed strings, with every value passed to prepare().
     *
     * @param string[] $types MIME types (one to three).
     * @return string[]
     */
    private static function type_args(array $types) {
        return array_slice(array_pad(array_values($types), 3, (string) reset($types)), 0, 3);
    }

    /**
     * Whether one attachment still waits for its copies, as waiting() would
     * list it (a source type without this format and quality signature), or
     * a running batch is converting it: run_batch() marks it done and
     * incomplete before it reads the files. A mark left by a batch that
     * stopped PHP does not count once its claim has expired.
     *
     * @phpstan-impure Reads meta that the conversion batch changes.
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    public static function is_waiting($attachment_id) {
        $attachment_id = (int) $attachment_id;
        $types = self::source_types();
        if (!$types || !in_array(get_post_mime_type($attachment_id), $types, true)) {
            return false;
        }
        wp_cache_delete($attachment_id, 'post_meta');
        if (get_post_meta($attachment_id, self::DONE, true) !== self::signature()) {
            return true;
        }
        $record = get_post_meta($attachment_id, self::META, true);
        return is_array($record) && !empty($record['incomplete']) && self::live_lease(self::CLAIM . $attachment_id);
    }

    /**
     * Whether a lease row (SEOProStack_Media_Storage::lease()) is held and
     * has not expired. Read past the options cache, as lease() does.
     *
     * @param string $name Option name.
     * @return bool
     */
    private static function live_lease($name) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lease rows are never cached; option_name's unique index.
        $held = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
        return '' !== $held && (int) strtok($held, ' ') >= time();
    }

    /**
     * Whether a background batch is running on this site.
     *
     * @return bool
     */
    private static function running() {
        for ($i = 1; $i <= 8; $i++) {
            if (self::live_lease(self::SLOT . $i)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Most background batches that convert at once on this site, each
     * claiming its own pictures (default 1, at most 8). More help only where
     * more than one process runs the batch (WP-Cron beside WP-CLI loops, or
     * several WP-CLI processes) and the server has cores to spare: each
     * converts one file at a time, and AVIF takes most of that time.
     *
     * @return int
     */
    private static function runners() {
        /**
         * Filter how many WebP and AVIF batches may convert at once.
         *
         * @param int $runners Default 1; 1 to 8.
         */
        return max(1, min(8, (int) apply_filters('seoprostack_nextgen_runners', 1)));
    }

    /**
     * Attachments for this batch to convert, newest first: waiting(), less
     * those it has dealt with and those whose watermark is still to come
     * (SEOProStack_Watermark_Images::mark_queued()), which marking would make
     * it convert again. ID-paged, so a long run of those cannot starve older
     * pictures, and bounded to a few pages per call.
     *
     * @param int   $limit  Most to return.
     * @param int[] $passed Attachments this batch has dealt with.
     * @return int[]
     */
    private static function convertible($limit, array $passed) {
        global $wpdb;
        $types = self::source_types();
        if (!$types) {
            return array();
        }
        $types  = self::type_args($types);
        $marks  = class_exists('SEOProStack_Watermark_Images');
        $cursor = $marks ? SEOProStack_Watermark_Images::library_cursor() : -1;
        $before = PHP_INT_MAX;
        $found  = array();
        $pages  = 0;
        do {
            if ($cursor < 0) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- ID-paged queue lookup, as waiting().
                $page = $wpdb->get_col($wpdb->prepare(
                    "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s) AND m.meta_id IS NULL AND p.ID < %d ORDER BY p.ID DESC LIMIT 50",
                    self::DONE,
                    self::signature(),
                    $types[0],
                    $types[1],
                    $types[2],
                    $before
                ));
            } else {
                // Mark every picture is running: pictures after its cursor
                // with no mark yet are still to be marked.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- ID-paged queue lookup; the watermark join uses the post_id index.
                $page = $wpdb->get_col($wpdb->prepare(
                    "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s LEFT JOIN {$wpdb->postmeta} w ON w.post_id = p.ID AND w.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s) AND m.meta_id IS NULL AND (p.ID <= %d OR w.meta_id IS NOT NULL) AND p.ID < %d ORDER BY p.ID DESC LIMIT 50",
                    self::DONE,
                    self::signature(),
                    SEOProStack_Watermark_Images::META,
                    $types[0],
                    $types[1],
                    $types[2],
                    $cursor,
                    $before
                ));
            }
            $page = array_map('intval', $page);
            // One query for the page's meta, which mark_queued() reads.
            update_meta_cache('post', $page);
            foreach ($page as $id) {
                $before = $id;
                if (in_array($id, $passed, true) || ($marks && SEOProStack_Watermark_Images::mark_queued($id))) {
                    continue;
                }
                $found[] = $id;
                if (count($found) >= $limit) {
                    return $found;
                }
            }
        } while (50 === count($page) && ++$pages < 10);
        return $found;
    }

    /**
     * Attachments waiting for copies, newest first.
     *
     * @param int $limit Most to return.
     * @return int[]
     */
    public static function waiting($limit) {
        global $wpdb;
        $types = self::source_types();
        if (!$types) {
            return array();
        }
        $types = self::type_args($types);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- queue lookup.
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s) AND m.meta_id IS NULL ORDER BY p.ID DESC LIMIT %d",
            self::DONE,
            self::signature(),
            $types[0],
            $types[1],
            $types[2],
            (int) $limit
        )));
    }

    /**
     * Counts for the settings card.
     *
     * @return array{done:int,total:int}
     */
    private static function counts() {
        global $wpdb;
        $types = self::source_types();
        if (!$types) {
            return array('done' => 0, 'total' => 0);
        }
        $types = self::type_args($types);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- settings screen only.
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s)",
            $types[0],
            $types[1],
            $types[2]
        ));
        $done  = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s)",
            self::DONE,
            self::signature(),
            $types[0],
            $types[1],
            $types[2]
        ));
        // phpcs:enable
        return array('done' => min($done, $total), 'total' => $total);
    }

    /**
     * Convert waiting pictures for up to BUDGET seconds, then schedule the
     * next batch if any are left. Up to runners() batches convert at once,
     * each claiming the picture it converts; pictures whose watermark is
     * still to come wait for it.
     */
    public static function run_batch() {
        if (!self::enabled()) {
            return;
        }
        // Next batch first, so a picture that stops PHP (a broken file, too
        // little memory) does not stop the queue.
        self::schedule(60);
        // A free runner slot; one left by a batch that stopped PHP expires.
        $slot    = '';
        $name    = '';
        $runners = self::runners();
        for ($i = 1; $i <= $runners && '' === $slot; $i++) {
            $name = self::SLOT . $i;
            $slot = SEOProStack_Media_Storage::lease($name);
        }
        if ('' === $slot) {
            return;
        }
        try {
            self::convert_part();
        } finally {
            SEOProStack_Media_Storage::release($slot, $name);
        }
        if (!self::waiting(1) && !self::running()) {
            wp_clear_scheduled_hook(self::HOOK);
            self::remove_compressx_block();
        }
    }

    /**
     * One batch's pictures, under its runner slot.
     */
    private static function convert_part() {
        $start = microtime(true);
        // Pictures this batch dealt with, and those that changed while they
        // were converted: their sizes may still be being made, so they wait
        // for the next batch.
        $passed = array();
        do {
            $ids = self::convertible(10, $passed);
            foreach ($ids as $id) {
                if (!self::more_time($start, self::BUDGET)) {
                    return;
                }
                $passed[] = $id;
                $claim    = SEOProStack_Media_Storage::lease(self::CLAIM . $id);
                if ('' === $claim) {
                    // Another batch converts it now.
                    continue;
                }
                try {
                    self::convert_claimed($id);
                } finally {
                    SEOProStack_Media_Storage::release($claim, self::CLAIM . $id);
                }
            }
        } while ($ids);
    }

    /**
     * Convert one picture now, under its claim, as a batch does: for Image
     * loading's new sizes (SEOProStack_Picture_Sizes, GH#1409), so they are
     * not sent as JPEG or PNG, nor cached in pages without their copies,
     * while they wait for the next batch. Nothing when switched off or
     * while another batch converts it.
     *
     * @param int $attachment_id Attachment ID.
     */
    public static function convert_now($attachment_id) {
        $id = (int) $attachment_id;
        if ($id < 1 || !self::enabled()) {
            return;
        }
        $claim = SEOProStack_Media_Storage::lease(self::CLAIM . $id);
        if ('' === $claim) {
            return;
        }
        try {
            self::convert_claimed($id);
        } finally {
            SEOProStack_Media_Storage::release($claim, self::CLAIM . $id);
        }
    }

    /**
     * Convert one claimed picture, unless another batch did meanwhile.
     *
     * @param int $id Attachment ID.
     */
    private static function convert_claimed($id) {
        wp_cache_delete($id, 'post_meta');
        if (self::signature() === get_post_meta($id, self::DONE, true)) {
            return;
        }
        // Marked as tried first: if PHP stops on it, it is not tried
        // again at the head of every batch.
        $record = get_post_meta($id, self::META, true);
        $record = is_array($record) ? $record : array();
        $record['incomplete'] = true;
        update_post_meta($id, self::META, $record);
        update_post_meta($id, self::DONE, self::signature());
        self::convert_attachment($id);
    }

    /**
     * Settings changed: update the rules and convert what the new settings
     * need. Pictures whose copies are up to date are passed over quickly.
     *
     * @param string $key   Setting key.
     * @param mixed  $value New value.
     */
    public static function setting_saved($key, $value) {
        if (self::KEY !== $key && 0 !== strpos($key, 'nextgen_')) {
            return;
        }
        self::sync_rules();
        if (self::enabled()) {
            self::schedule();
        } else {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    /**
     * Once a day, in WP-Cron, WP-CLI or an admin screen: start the batches
     * again when pictures wait and none is scheduled (GH#1396). Batches start
     * when settings are saved, pictures are uploaded or edited, or the
     * settings panel opens, and stop when nothing waits; but what they make
     * can change with none of those, when this server's image editor learns
     * AVIF or a new setting's default reaches the site. Every picture then
     * waits for the new copies, until someone opens the settings panel,
     * which on a network's other sites may be never. The day's mark is
     * autoloaded, so on other requests the check reads no more than that.
     */
    public static function maybe_restart() {
        $now  = time();
        $last = (int) get_option(self::RESTART, 0);
        if ($last <= $now && $last > $now - DAY_IN_SECONDS) {
            return;
        }
        update_option(self::RESTART, $now, true);
        if (!wp_next_scheduled(self::HOOK) && self::waiting(1)) {
            self::schedule();
        }
    }

    /* --------------------------------------------------------------------- */
    /* Serving                                                                */
    /* --------------------------------------------------------------------- */

    /**
     * Whether this site names its copies in <picture> tags instead of
     * sending them at the originals' addresses.
     *
     * @return bool
     */
    private static function picture_mode() {
        return (bool) SEOProStack_Settings::get('nextgen_picture');
    }

    /**
     * A rendered block's pictures (GH#792), except while a content filter
     * whose own later pictures() pass is still to come is running (GH#1436):
     * that pass wraps them. Blocks render early in post content (do_blocks at
     * 9), block widgets and Kadence Pro's Elements, before core's
     * wp_filter_content_tags adds width, height, srcset and sizes, so a
     * <picture> made here listed only the address saved in the block, and
     * browsers fetched that file (on one Kadence page a cover block's
     * 2,048 px AVIF copy, 241 KB, where its 768 px copy is 21 KB). The later
     * pass sees the finished <img>.
     *
     * @param mixed $html Rendered block.
     * @return mixed
     */
    public static function rendered_block($html) {
        global $wp_filter;

        foreach (self::CONTENT_FILTERS as $filter) {
            if (!doing_filter($filter)) {
                continue;
            }
            $ours = has_filter($filter, array(__CLASS__, 'pictures'));
            if (false === $ours) {
                continue;
            }
            $hook = $wp_filter[$filter] ?? null;
            $at   = $hook instanceof WP_Hook ? $hook->current_priority() : false;
            // Running before our pass (or unknown): it comes later.
            if (false === $at || $at < $ours) {
                return $html;
            }
        }
        return self::pictures($html);
    }

    /**
     * Wrap each picture of the uploads folder that has an AVIF or WebP copy
     * in a <picture> tag naming the copies. Pictures already in a <picture>
     * tag, and in scripts, text areas and noscript, are left alone, so
     * running twice changes nothing. Front-end pages only.
     *
     * @param mixed $html HTML.
     * @return mixed
     */
    public static function pictures($html) {
        if (!is_string($html) || false === stripos($html, '<img') || !self::picture_request()) {
            return $html;
        }
        $parts = preg_split('#(<(picture|script|textarea|noscript)\b.*?</\2\s*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $html;
        }
        $out = '';
        // Parts: text, then each skipped block followed by its tag name.
        for ($i = 0, $n = count($parts); $i < $n; $i += 3) {
            $out .= (string) preg_replace_callback('/<img\b[^>]*>/i', function ($m) {
                return self::picture($m[0]);
            }, $parts[$i]);
            if (isset($parts[$i + 1])) {
                $out .= $parts[$i + 1];
            }
        }
        return $out;
    }

    /**
     * Whether this request gets <picture> tags: front-end pages, not feeds,
     * REST responses (the editors) or the admin.
     *
     * @return bool
     */
    private static function picture_request() {
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        return !(isset($GLOBALS['wp_query']) && is_feed());
    }

    /**
     * One <img> tag in a <picture> tag with a <source> for each format that
     * has a copy of one of its addresses. In a source, an address without a
     * copy keeps the original, so every width stays on offer.
     *
     * @param string $img <img> tag.
     * @return string
     */
    private static function picture($img) {
        $src = self::attribute($img, 'src');
        if ('' === $src) {
            return $img;
        }
        $srcset     = self::attribute($img, 'srcset');
        $candidates = array();
        foreach ('' !== $srcset ? explode(',', $srcset) : array($src) as $candidate) {
            // An address, then an optional width or density descriptor.
            if (preg_match('/^\s*(\S+)(?:\s+(\S.*?))?\s*$/s', $candidate, $m)) {
                $candidates[] = array($m[1], isset($m[2]) ? ' ' . $m[2] : '');
            }
        }
        $sizes   = self::attribute($img, 'sizes');
        $sources = '';
        foreach (self::FORMATS as $format => $mime) {
            if (SEOProStack_Settings::get('nextgen_' . $format)) {
                $sources .= self::source($candidates, $format, $mime, $sizes);
            }
        }
        if ('' === $sources) {
            return $img;
        }
        // display: contents lays the picture out as the <img> alone.
        return '<picture class="sps-picture" style="display:contents">' . $sources . $img . '</picture>';
    }

    /**
     * A <source> for one format: each address with its copy where there is
     * one, else the original (for AVIF, its WebP copy first). '' when no
     * address has a copy.
     *
     * @param array[] $candidates Address and descriptor pairs.
     * @param string  $format     avif or webp.
     * @param string  $mime       Its MIME type.
     * @param string  $sizes      The <img> tag's sizes, or ''.
     * @return string
     */
    private static function source(array $candidates, $format, $mime, $sizes) {
        $list   = array();
        $copies = 0;
        // A file keeps its AVIF copy only when it is smaller than its WebP
        // copy (GH#1536), so a width without one offers that WebP copy:
        // every browser that shows AVIF shows WebP.
        $webp = 'avif' === $format && SEOProStack_Settings::get('nextgen_webp');
        foreach ($candidates as $candidate) {
            list($url, $descriptor) = $candidate;
            $copy = self::copy_url($url, $format);
            if ('' !== $copy) {
                $url = $copy;
                ++$copies;
            } elseif ($webp) {
                $copy = self::copy_url($url, 'webp');
                $url  = '' !== $copy ? $copy : $url;
            }
            $list[] = $url . $descriptor;
        }
        if (!$copies) {
            return '';
        }
        $sizes = '' !== $sizes ? ' sizes="' . esc_attr($sizes) . '"' : '';
        // Browsers give <source> no display: none of their own, so in a
        // display: contents picture each one became an item of the parent's
        // flex or grid layout and took a gap. Hiding them leaves only the
        // <img>; the browser still picks among them.
        return '<source type="' . esc_attr($mime) . '" srcset="' . esc_attr(implode(', ', $list)) . '"' . $sizes . ' style="display:none">';
    }

    /**
     * The address of a picture's copy in one format: cloud storage's copy,
     * else the file next to the picture in the uploads folder. '' when it
     * has none.
     *
     * @param string $url    Picture address.
     * @param string $format avif or webp.
     * @return string
     */
    public static function copy_url($url, $format) {
        $remote = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::format_url($url, $format) : '';
        if ('' !== $remote) {
            return $remote;
        }
        $path = self::upload_path($url);
        return '' !== $path && is_file($path . '.' . $format) ? $url . '.' . $format : '';
    }

    /**
     * Whether pages name the copies (Copies at their own addresses), so
     * background pictures set in CSS name them too.
     *
     * @return bool
     */
    public static function names_copies() {
        return self::enabled() && self::picture_mode();
    }

    /**
     * The address browsers take first for a background picture, with its
     * MIME type: its AVIF, else its WebP copy, among the formats switched
     * on, when pages name copies. Else the picture's own address and ''.
     *
     * @param string $url Picture address.
     * @return array{0:string,1:string}
     */
    public static function first_copy($url) {
        $copies = self::names_copies() ? self::css_copies($url) : array();
        return $copies ? $copies[0] : array($url, '');
    }

    /**
     * A background picture's CSS value naming its copies, image-set() as
     * css_image_sets() writes it for Kadence Blocks rows, when pages name
     * copies; '' when they do not or it has none (GH#1221).
     *
     * @param string $url Picture address.
     * @return string
     */
    public static function background_set($url) {
        return self::names_copies() && is_string($url) ? self::image_set($url) : '';
    }

    /**
     * A background picture's copies, best first, as address and MIME type,
     * among the formats switched on. None when an address could not go in
     * CSS's url('…') as it is.
     *
     * @param string $url Picture address.
     * @return array<int,array{0:string,1:string}>
     */
    private static function css_copies($url) {
        static $copies = array();
        if (isset($copies[$url])) {
            return $copies[$url];
        }
        $list = array();
        if (self::css_url($url)) {
            foreach (self::FORMATS as $format => $mime) {
                $copy = SEOProStack_Settings::get('nextgen_' . $format) ? self::copy_url($url, $format) : '';
                if ('' !== $copy && self::css_url($copy)) {
                    $list[] = array($copy, $mime);
                }
            }
        }
        $copies[$url] = $list;
        return $list;
    }

    /**
     * Whether an address can go in CSS's url('…') as it is.
     *
     * @param string $url Address.
     * @return bool
     */
    private static function css_url($url) {
        return is_string($url) && '' !== $url && !preg_match('/[\s\'"()<>\\\\]/', $url);
    }

    /**
     * image-set() naming a background picture's copies, then the picture.
     * Browsers take the first type they can show. '' when it has no copy.
     *
     * @param string $url Picture address.
     * @return string
     */
    private static function image_set($url) {
        $list = array();
        foreach (self::css_copies($url) as $copy) {
            $list[] = "url('" . $copy[0] . "') type('" . $copy[1] . "')";
        }
        return $list ? 'image-set(' . implode(', ', $list) . ", url('" . $url . "'))" : '';
    }

    /**
     * After each background-image: url() of a picture with copies, a second
     * background-image naming them in image-set(). Browsers that support it
     * take a copy; the rest drop it and keep the url() (GH#1204). Only
     * declarations of one picture are changed, and running twice changes
     * nothing.
     *
     * @param mixed $css Style sheet, or a style attribute's value.
     * @return mixed
     */
    public static function css_image_sets($css) {
        if (!is_string($css) || false === stripos($css, 'background-image')) {
            return $css;
        }
        $replaced = 0;
        $out      = preg_replace_callback(
            '/background-image\s*:\s*url\(\s*([\'"]?)([^\'"()\s]++)\1\s*\)(\s*!\s*important)?+/i',
            function ($m) use ($css) {
                return self::with_image_set($css, $m);
            },
            $css,
            -1,
            $replaced,
            PREG_OFFSET_CAPTURE
        );
        return is_string($out) ? $out : $css;
    }

    /**
     * One background-image: url() declaration, with the image-set() after
     * it. Unchanged unless the declaration ends there (only a picture in
     * it), or when an image-set() follows already (a second run).
     *
     * @param string $css Style sheet being changed.
     * @param array  $m   The declaration's match, with offsets.
     * @return string
     */
    private static function with_image_set($css, array $m) {
        $end = $m[0][1] + strlen($m[0][0]);
        if (!preg_match('/\G\s*(?:;|\}|$)/', $css, $next, 0, $end) || preg_match('/\G\s*;\s*background-image\s*:\s*image-set\(/i', $css, $next, 0, $end)) {
            return $m[0][0];
        }
        $set = self::image_set($m[2][0]);
        if ('' === $set) {
            return $m[0][0];
        }
        // The last group is there only when it matched !important.
        return $m[0][0] . ';background-image:' . $set . (isset($m[3]) && -1 !== $m[3][1] ? '!important' : '');
    }

    /**
     * Kadence Blocks' background slider slides, and rows whose background
     * is set inline: name the copies in the style attribute.
     *
     * @param mixed $attrs HTML attributes.
     * @return mixed
     */
    public static function kadence_attrs($attrs) {
        if (is_array($attrs) && isset($attrs['style']) && is_string($attrs['style']) && self::picture_request()) {
            $attrs['style'] = self::css_image_sets($attrs['style']);
        }
        return $attrs;
    }

    /**
     * The CSS Kadence Blocks prints just before a row or column that was not
     * styled in the head.
     *
     * @param mixed $html Block HTML.
     * @return mixed
     */
    public static function kadence_block_css($html) {
        if (!is_string($html) || 0 !== strpos($html, '<style>') || !self::picture_request()) {
            return $html;
        }
        $end = strpos($html, '</style>');
        if (false === $end) {
            return $html;
        }
        return '<style>' . self::css_image_sets(substr($html, 7, $end - 7)) . substr($html, $end);
    }

    /**
     * The block CSS Kadence Blocks and Kadence Blocks Pro (Advanced Slider
     * slides, GH#1312) print in the head, just before it is printed.
     */
    public static function kadence_head_css() {
        $styles = wp_styles();
        foreach (array('kadence_blocks_css', 'kadence_blocks_pro_css') as $handle) {
            $after = $styles->get_data($handle, 'after');
            if (is_array($after) && $after) {
                $styles->add_data($handle, 'after', array_map(array(__CLASS__, 'css_image_sets'), $after));
            }
        }
    }

    /**
     * An attribute's value in a tag, decoded; '' when missing.
     *
     * @param string $tag  HTML tag.
     * @param string $name Attribute name.
     * @return string
     */
    private static function attribute($tag, $name) {
        if (!preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m)) {
            return '';
        }
        // Double-quoted, single-quoted or bare: the last group that matched.
        $value = (string) end($m);
        return trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'), " \n\r\t\v\x00");
    }

    /**
     * The file behind an address in this site's uploads folder that can
     * have copies; '' for other addresses (other sites, cloud storage,
     * queries, other file types).
     *
     * @param string $url Address.
     * @return string
     */
    private static function upload_path($url) {
        static $base = null;
        if (null === $base) {
            $uploads = wp_get_upload_dir();
            $base    = empty($uploads['error']) && !empty($uploads['baseurl']) ? array(
                'url'  => (string) preg_replace('#^https?:#i', '', untrailingslashit($uploads['baseurl'])),
                'path' => (string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH),
                'dir'  => untrailingslashit($uploads['basedir']),
            ) : array();
        }
        if (!$base || !preg_match('/\.(?:jpe?g|png|webp)$/i', $url) || false !== strpbrk($url, '?#\\')) {
            return '';
        }
        $url = (string) preg_replace('#^https?:#i', '', $url);
        if (0 === strpos($url, $base['url'] . '/')) {
            $relative = substr($url, strlen($base['url']));
        } elseif ('' !== $base['path'] && '/' === $url[0] && '/' !== substr($url, 1, 1) && 0 === strpos($url, untrailingslashit($base['path']) . '/')) {
            $relative = substr($url, strlen(untrailingslashit($base['path'])));
        } else {
            return '';
        }
        $relative = rawurldecode($relative);
        if (false !== strpos($relative, '..')) {
            return '';
        }
        return $base['dir'] . $relative;
    }

    /**
     * Uploads folder of the main site (every site's uploads are below it).
     *
     * @return array{dir:string,url:string}|null
     */
    public static function main_uploads() {
        $switched = false;
        if (is_multisite() && !is_main_site()) {
            switch_to_blog(get_main_site_id());
            $switched = true;
        }
        $uploads = wp_upload_dir(null, false);
        if ($switched) {
            restore_current_blog();
        }
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return null;
        }
        return array(
            'dir' => untrailingslashit(wp_normalize_path($uploads['basedir'])),
            'url' => untrailingslashit((string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH)),
        );
    }

    /**
     * Whether this site's uploads are below the folder the rules cover.
     *
     * @return bool
     */
    private static function covered() {
        $main    = self::main_uploads();
        $uploads = wp_upload_dir(null, false);
        if (!$main || empty($uploads['basedir'])) {
            return false;
        }
        $dir = untrailingslashit(wp_normalize_path($uploads['basedir']));
        return $dir === $main['dir'] || 0 === strpos($dir, $main['dir'] . '/');
    }

    /**
     * This site's part of the rules.
     *
     * @return array{webp:bool,avif:bool,private:bool,picture:bool}
     */
    private static function site_rules() {
        $picture = self::picture_mode();
        return array(
            'webp'    => (bool) SEOProStack_Settings::get('nextgen_webp'),
            'avif'    => (bool) SEOProStack_Settings::get('nextgen_avif'),
            'private' => !$picture && (bool) SEOProStack_Settings::get('nextgen_private'),
            'picture' => $picture,
        );
    }

    /**
     * Rules for the uploads folder's .htaccess (Apache and LiteSpeed).
     *
     * @param array $flags webp, avif, private, picture (every site names its copies).
     * @return string[] Empty when no format is served.
     */
    public static function htaccess_rules(array $flags) {
        if (empty($flags['webp']) && empty($flags['avif'])) {
            return array();
        }
        if (!empty($flags['picture'])) {
            // Each address sends one file, so caches need no Vary and may keep it.
            return array(
                '# Pages name the AVIF and WebP copies in <picture> tags; each address sends one format.',
                '<IfModule mod_mime.c>',
                'AddType image/avif .avif',
                'AddType image/webp .webp',
                '</IfModule>',
            );
        }
        $lines = array(
            '# Browsers that accept AVIF or WebP get the smaller copy at the same address.',
            '<IfModule mod_rewrite.c>',
            'RewriteEngine On',
        );
        if (!empty($flags['avif'])) {
            $lines[] = 'RewriteCond %{HTTP_ACCEPT} image/avif';
            $lines[] = 'RewriteCond %{REQUEST_FILENAME}.avif -f';
            $lines[] = 'RewriteRule ^(.+)\.(jpe?g|png|webp)$ $1.$2.avif [NC,T=image/avif,L]';
        }
        if (!empty($flags['webp'])) {
            $lines[] = 'RewriteCond %{HTTP_ACCEPT} image/webp';
            $lines[] = 'RewriteCond %{REQUEST_FILENAME}.webp -f';
            $lines[] = 'RewriteRule ^(.+)\.(jpe?g|png)$ $1.$2.webp [NC,T=image/webp,L]';
        }
        $lines[] = '</IfModule>';
        $lines[] = '<IfModule mod_mime.c>';
        $lines[] = 'AddType image/avif .avif';
        $lines[] = 'AddType image/webp .webp';
        $lines[] = '</IfModule>';
        // Caches must keep one version per Accept header.
        $lines[] = '<IfModule mod_headers.c>';
        $lines[] = '<FilesMatch "(?i)\.(jpe?g|png|webp)(\.(webp|avif))?$">';
        $lines[] = 'Header merge Vary Accept';
        if (!empty($flags['private'])) {
            $lines[] = 'Header always set Cache-Control "private"';
        }
        $lines[] = '</FilesMatch>';
        $lines[] = '</IfModule>';
        return $lines;
    }

    /**
     * Nginx configuration lines.
     *
     * @return string
     */
    public static function nginx_rules() {
        $uploads = self::main_uploads();
        $path    = $uploads ? $uploads['url'] : '/wp-content/uploads';
        if (self::picture_mode()) {
            // Copies take this block instead of other image blocks, so lines such as expires go here too.
            return '# In the server { } block, before other image locations (copy their expires lines here):' . "\n"
                . 'location ~* ^' . preg_quote($path, '#') . '/.+\.(jpe?g|png|webp)\.(avif|webp)$ { types { image/avif avif; image/webp webp; } }';
        }
        return implode("\n", array(
            '# In the http { } block:',
            'map $http_accept $sps_avif { default ".none"; "~*image/avif" ".avif"; }',
            'map $http_accept $sps_webp { default ".none"; "~*image/webp" ".webp"; }',
            '',
            '# In the server { } block, before other image locations:',
            'location ~* ^' . preg_quote($path, '#') . '/.+\.(jpe?g|png|webp)$ {',
            '    # Pictures use this block instead of other image blocks, so copy',
            '    # their lines here too (such as expires).',
            '    add_header Vary Accept;',
            '    types { image/avif avif; image/webp webp; image/jpeg jpg jpeg; image/png png; }',
            '    try_files $uri$sps_avif $uri$sps_webp $uri =404;',
            '}',
        ));
    }

    /**
     * Whether the server is Nginx (which does not read .htaccess files).
     *
     * @return bool
     */
    private static function is_nginx() {
        global $is_nginx;
        return !empty($is_nginx);
    }

    /**
     * Whether the server is LiteSpeed (Enterprise, OpenLiteSpeed or Web
     * ADC), which keeps .htaccess rules in memory.
     *
     * @return bool
     */
    private static function is_litespeed() {
        return SEOProStack_Litespeed::is_server();
    }

    /**
     * Ask this site's own server for a converted picture, as a browser that
     * accepts AVIF and WebP, and see whether it sends the copy. LiteSpeed can
     * keep old rules in memory, and some servers ignore .htaccess files, so
     * written rules are not always working rules. Settings screen only; the
     * answer is kept for a week (a few minutes when it got the original) and
     * until the rules change.
     *
     * @param array $sites Sites using the rules (site ID => flags).
     * @return string copy, original or unknown (nothing to test, or no answer).
     */
    private static function check_rules(array $sites) {
        $rules  = md5((string) wp_json_encode(self::rules_for($sites))); // NOSONAR: a fingerprint to notice changes, not security.
        $cached = get_transient(self::CHECK);
        if (is_array($cached) && isset($cached['rules'], $cached['result']) && $cached['rules'] === $rules) {
            return $cached['result'];
        }
        $sample = self::sample_copy();
        if (!$sample) {
            return 'unknown';
        }
        $picture = self::all_pictures($sites);
        if ($picture) {
            // The copy at its own address, which must come with its type.
            $sample['url']  .= '.' . $sample['format'];
            $sample['type']  = self::FORMATS[$sample['format']];
        }
        $response = wp_remote_head(add_query_arg('sps-check', time(), $sample['url']), array(
            // One static picture from this site's own server; the settings screen waits on it.
            'timeout'     => 3,
            'redirection' => 2,
            'headers'     => array('Accept' => 'image/avif,image/webp,image/*,*/*;q=0.8'),
            // As core's own loopback requests (WP_Site_Health).
            'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
        ));
        $result = self::check_result($response, $sample['type'], $picture);
        set_transient(self::CHECK, array('rules' => $rules, 'result' => $result), 'copy' === $result ? WEEK_IN_SECONDS : 5 * MINUTE_IN_SECONDS);
        return $result;
    }

    /**
     * What a rules check's answer was.
     *
     * @param array|WP_Error $response Response.
     * @param string         $type     MIME type asked for: the original's, or the copy's at its own address.
     * @param bool           $picture  Whether the copy was asked for at its own address.
     * @return string copy, original or unknown.
     */
    private static function check_result($response, $type, $picture) {
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return 'unknown';
        }
        $got = wp_remote_retrieve_header($response, 'content-type');
        $got = strtolower(is_array($got) ? (string) end($got) : $got);
        if ($picture) {
            return false !== strpos($got, $type) ? 'copy' : 'original';
        }
        // A WebP original only has an AVIF copy.
        return (false !== strpos($got, 'image/avif') || false !== strpos($got, 'image/webp')) && false === strpos($got, $type) ? 'copy' : 'original';
    }

    /**
     * Address of a recent picture whose main file has a copy.
     *
     * @return array{url:string,type:string,format:string}|null
     */
    private static function sample_copy() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 20 rows, settings screen only, at most every few minutes.
        $ids = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id DESC LIMIT 20", self::META));
        foreach (array_map('intval', $ids) as $id) {
            $record = get_post_meta($id, self::META, true);
            $file   = get_attached_file($id);
            $url    = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::local_url($id) : wp_get_attachment_url($id);
            if (!$file || !$url || !is_array($record)) {
                continue;
            }
            $name = wp_basename($file);
            if (empty($record['files'][$name])) {
                continue;
            }
            foreach ($record['files'][$name] as $format => $bytes) {
                if ($bytes > 0 && isset(self::FORMATS[$format]) && is_file($file . '.' . $format)) {
                    return array('url' => $url, 'type' => (string) get_post_mime_type($id), 'format' => $format);
                }
            }
        }
        return null;
    }

    /**
     * Sync the rules when this site's part changed since the last sync.
     * Reads one autoloaded option otherwise, plus the network's list on
     * multisite.
     */
    public static function maybe_sync_rules() {
        if (!self::enabled()) {
            // Switched off, or waiting for CompressX: leave the rules only
            // if this site is still marked as using them.
            if (false !== get_option(self::SYNCED)) {
                self::sync_rules();
            }
            return;
        }
        $synced = get_option(self::SYNCED) === md5((string) wp_json_encode(self::site_rules())); // NOSONAR: a fingerprint to notice changed settings, not security.
        if ($synced && is_multisite()) {
            // The network's list is cleared when the plugin is deactivated
            // network-wide; this site must join it again.
            $state  = get_site_option(self::RULES);
            $synced = is_array($state) && isset($state['sites'][get_current_blog_id()]);
        }
        if (!$synced) {
            self::sync_rules();
        }
    }

    /**
     * Keep the .htaccess rules in step with the sites using them. The block
     * is shared by every site on a network: it serves the formats any site
     * uses, and is removed when no site uses the feature.
     */
    public static function sync_rules() {
        $state = (array) get_site_option(self::RULES, array());
        $old   = isset($state['sites']) && is_array($state['sites']) ? $state['sites'] : array();
        $sites = $old;
        $blog  = get_current_blog_id();
        $new   = !isset($sites[$blog]);

        if (self::enabled()) {
            $sites[$blog] = self::site_rules();
        } else {
            unset($sites[$blog]);
        }
        if (!$sites && !$old) {
            delete_option(self::SYNCED);
            return;
        }

        $status = self::write_rules(self::rules_for($sites));
        if ($sites) {
            update_site_option(self::RULES, array('sites' => $sites, 'status' => $status));
        } else {
            delete_site_option(self::RULES);
        }

        if (isset($sites[$blog])) {
            // Retry on the next admin page while the file cannot be written.
            if ('unwritable' === $status) {
                delete_option(self::SYNCED);
            } else {
                update_option(self::SYNCED, md5((string) wp_json_encode($sites[$blog])), true); // NOSONAR: a fingerprint to notice changed settings, not security.
            }
            if ($new) {
                self::schedule();
            }
        } else {
            delete_option(self::SYNCED);
        }
    }

    /**
     * Rules for every site using the feature.
     *
     * @param array $sites Site ID => flags.
     * @return string[]
     */
    private static function rules_for(array $sites) {
        $flags = array('webp' => false, 'avif' => false, 'private' => false);
        foreach ($sites as $site) {
            foreach ($flags as $flag => $on) {
                $flags[$flag] = $on || !empty($site[$flag]);
            }
        }
        $flags['picture'] = self::all_pictures($sites);
        return self::htaccess_rules($flags);
    }

    /**
     * Whether every site using the shared rules names its copies in
     * <picture> tags. The Accept rules stay while any site sends copies at
     * the originals' addresses.
     *
     * @param array $sites Site ID => flags.
     * @return bool
     */
    private static function all_pictures(array $sites) {
        foreach ($sites as $site) {
            if (empty($site['picture'])) {
                return false;
            }
        }
        return (bool) $sites;
    }

    /**
     * .htaccess file in the main uploads folder.
     *
     * @return string
     */
    private static function htaccess_path() {
        $uploads = self::main_uploads();
        return $uploads ? $uploads['dir'] . '/.htaccess' : '';
    }

    /**
     * Write or remove the .htaccess block.
     *
     * @param string[] $lines Rules; empty removes the block.
     * @return string written, removed, unwritable or nginx
     */
    public static function write_rules(array $lines) {
        $file = self::htaccess_path();
        if (!$file) {
            return 'unwritable';
        }
        if (!$lines) {
            return self::remove_block($file) ? 'removed' : 'unwritable';
        }
        if (self::is_nginx()) {
            // Nginx ignores .htaccess; leave the uploads folder alone.
            self::remove_block($file);
            return 'nginx';
        }
        if (!(is_file($file) ? wp_is_writable($file) : wp_is_writable(dirname($file)))) {
            return 'unwritable';
        }
        if (!function_exists('insert_with_markers')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        if (!insert_with_markers($file, self::MARKER, $lines)) {
            return 'unwritable';
        }
        self::remove_compressx_block();
        return 'written';
    }

    /**
     * Remove the block, markers included.
     *
     * @param string $file   .htaccess path.
     * @param string $marker Block marker.
     * @return bool Whether the file has no block now.
     */
    public static function remove_block($file, $marker = self::MARKER) {
        if (is_link($file)) {
            return false;
        }
        if (!is_file($file)) {
            return true;
        }
        if (!wp_is_writable($file)) {
            return false;
        }
        // Coordinate the read and write with core's insert_with_markers().
        $handle = fopen($file, 'r+'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- locked local rules update, as core does.
        if (false === $handle) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            $contents = stream_get_contents($handle);
            if (false === $contents) {
                return false;
            }
            if (false === strpos($contents, '# BEGIN ' . $marker)) {
                return true;
            }
            $quoted  = preg_quote($marker, '/');
            $cleaned = preg_replace('/^# BEGIN ' . $quoted . '\r?\n.*?^# END ' . $quoted . '\r?$(\n|$)/ms', '', $contents);
            if (null === $cleaned || false !== strpos($cleaned, '# BEGIN ' . $marker) || false !== strpos($cleaned, '# END ' . $marker)) {
                return false;
            }
            $cleaned = ltrim($cleaned, "\r\n");
            // Keep the file even when empty: unlinking a locked file would
            // let another writer lock a different inode at the same path.
            if (!rewind($handle) || !ftruncate($handle, 0)) {
                return false;
            }
            return strlen($cleaned) === fwrite($handle, $cleaned) && fflush($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- locked local rules update.
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- close our local rules handle.
        }
    }

    /**
     * Whether every site has finished taking over the shared CompressX folder.
     * Read activation lists afresh: active_plugins() caches the current site.
     *
     * @return bool
     */
    private static function compressx_cleanup_ready() {
        return '' === self::compressx_cleanup_blocker();
    }

    /**
     * Why the shared CompressX folder cannot be retired yet, naming the site
     * on a network: empty once every site has finished taking it over.
     *
     * @param string $mode What to do with pictures marked done whose file is
     *                     back (record_state() "back"): queue (background
     *                     batches convert them), convert (now, for the
     *                     WP-CLI cleanup) or check (nothing, for --dry-run).
     * @return string
     */
    private static function compressx_cleanup_blocker($mode = 'queue') {
        $offset = 0;
        do {
            $ids = is_multisite() ? get_sites(array('fields' => 'ids', 'number' => 50, 'offset' => $offset)) : array(get_current_blog_id());
            foreach ($ids as $id) {
                if (is_multisite()) {
                    switch_to_blog((int) $id);
                }
                try {
                    $reason = self::site_cleanup_blocker($mode);
                } finally {
                    if (is_multisite()) {
                        restore_current_blog();
                    }
                }
                if ('' !== $reason) {
                    /* translators: 1: site ID, 2: why the cleanup cannot run there. */
                    return is_multisite() ? sprintf(__('Site %1$d: %2$s', 'seoprostack'), (int) $id, $reason) : $reason;
                }
            }
            $offset += 50;
        } while (is_multisite() && count($ids) === 50);
        return '';
    }

    /**
     * Why the current site has not finished taking over the CompressX
     * folder, or an empty string.
     *
     * @param string $mode queue, convert or check (compressx_cleanup_blocker()).
     * @return string
     */
    private static function site_cleanup_blocker($mode) {
        $plugins = array_merge(self::stored_active_plugins(), array_keys((array) get_site_option('active_sitewide_plugins', array())));
        foreach ($plugins as $plugin) {
            if ('compressx' === dirname($plugin)) {
                return __('CompressX is still active. Deactivate it first.', 'seoprostack');
            }
        }
        if (!self::switched_on() || !self::formats()) {
            return __('WebP and AVIF images is off or makes no format here.', 'seoprostack');
        }
        if (self::running()) {
            return __('A conversion batch is running. Try again in a few minutes.', 'seoprostack');
        }
        // Before the queue: this can queue again pictures whose file is back.
        $failed = self::conversion_failed($mode);
        if ($failed) {
            /* translators: %s: attachment IDs, comma-separated. */
            return sprintf(__('Copies of some pictures could not be made, or their conversion stopped (attachments %s). Make their copies again (Media → Library, Make WebP and AVIF copies), then run the cleanup again.', 'seoprostack'), implode(', ', $failed));
        }
        if (self::waiting(1)) {
            $counts = self::counts();
            $left   = max(1, $counts['total'] - $counts['done']);
            /* translators: %d: number of pictures. */
            return sprintf(_n('%d picture is waiting to be converted. Run wp seoprostack convert-images first.', '%d pictures are waiting to be converted. Run wp seoprostack convert-images first.', $left, 'seoprostack'), $left);
        }
        return '';
    }

    /**
     * Attachments marked done whose copies failed or whose conversion
     * stopped. A tried attachment can be marked done even when an individual
     * copy failed. Page the indexed metadata lookup; never delete potentially
     * usable legacy copies merely because those failed attempts left the
     * queue empty.
     *
     * Skipped attachments (not a picture, or no file) are not failures. One
     * skipped, or marked done without a record (older versions), whose file
     * is a picture that exists now is not a failure either: it is queued
     * again, or converted now (GitHub issue #787).
     *
     * @param string $mode queue, convert or check (compressx_cleanup_blocker()).
     * @return int[] Up to ten attachment IDs.
     */
    private static function conversion_failed($mode = 'queue') {
        global $wpdb;
        $after  = 0;
        $failed = array();
        $queued = false;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- indexed, paged cleanup preflight only.
            $ids = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT 50", self::DONE, $after));
            foreach ($ids as $id) {
                $id     = (int) $id;
                $after  = $id;
                $record = get_post_meta($id, self::META, true);
                $state  = self::record_state($id, $record);
                if ('back' === $state && 'convert' === $mode) {
                    $record = self::convert_attachment($id);
                    $state  = is_wp_error($record) ? 'ok' : self::record_state($id, $record);
                } elseif ('back' === $state && 'queue' === $mode) {
                    if ($id > 0) {
                        delete_post_meta($id, self::DONE);
                    }
                    $queued = true;
                }
                if ('failed' === $state) {
                    $failed[] = $id;
                    if (count($failed) >= 10) {
                        break 2;
                    }
                }
            }
        } while (count($ids) === 50);
        if ($queued && self::enabled()) {
            self::schedule();
        }
        return $failed;
    }

    /**
     * How a done attachment's record counts for the CompressX cleanup.
     *
     * @param int   $id     Attachment ID.
     * @param mixed $record Its record (self::META).
     * @return string ok, failed, or back (skipped, but its picture file is
     *                there now).
     */
    private static function record_state($id, $record) {
        $skipped = !is_array($record) || !empty($record['skipped']);
        if ($skipped || !empty($record['incomplete'])) {
            $file   = get_attached_file($id);
            $exists = $file && is_file($file) && in_array(get_post_mime_type($id), self::source_types(), true);
            if (!$exists) {
                return 'ok';
            }
            return $skipped ? 'back' : 'failed';
        }
        foreach (isset($record['files']) && is_array($record['files']) ? $record['files'] : array() as $formats) {
            if (is_array($formats) && in_array(-1, $formats, true)) {
                return 'failed';
            }
        }
        return 'ok';
    }

    /**
     * Retire CompressX's rules only once conversion has finished everywhere.
     *
     * @return bool
     */
    private static function remove_compressx_block() {
        $file = self::htaccess_path();
        if (!$file || is_link($file) || (is_file($file) && !is_readable($file))) {
            return false;
        }
        if (!is_file($file)) {
            return true;
        }
        $contents = (string) file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local rules preflight.
        if (false === strpos($contents, '# BEGIN CompressX')) {
            return true;
        }
        if (!self::compressx_cleanup_ready()) {
            return false;
        }
        delete_transient(self::CHECK);
        return self::remove_block($file, 'CompressX');
    }

    /**
     * Inspect leftover files without following symbolic links. No visitor work.
     *
     * @return array{files:int,bytes:int}|WP_Error
     */
    private static function compressx_leftovers() {
        $path = WP_CONTENT_DIR . '/compressx-nextgen';
        $size = array('files' => 0, 'bytes' => 0);
        if (!file_exists($path) && !is_link($path)) {
            return $size;
        }
        if (is_link($path) || !is_dir($path)) {
            return new WP_Error('nextgen_compressx_path', __('The CompressX folder is not a regular folder. No files were removed.', 'seoprostack'));
        }
        try {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isLink() || !$file->isFile()) {
                    return new WP_Error('nextgen_compressx_link', __('The CompressX folder contains a link or a special file. No files were removed.', 'seoprostack'));
                }
                $size['files']++;
                $size['bytes'] += $file->getSize();
            }
        } catch (UnexpectedValueException $error) {
            return new WP_Error('nextgen_compressx_read', __('The CompressX folder could not be read. No files were removed.', 'seoprostack'));
        }
        return $size;
    }

    /**
     * Remove leftover temporary copies of earlier versions from the uploads
     * folders (each site's, on a network): only this plugin's own temporary
     * names, older than an hour, never following links.
     *
     * @param bool $dry Count without deleting.
     * @return array{files:int,bytes:int}
     */
    private static function cleanup_temp($dry) {
        $result = array('files' => 0, 'bytes' => 0);
        $seen   = array();
        $cutoff = time() - HOUR_IN_SECONDS;
        foreach (self::upload_roots() as $root) {
            self::cleanup_temp_in_root($root, $cutoff, $dry, $seen, $result);
        }
        return $result;
    }

    /**
     * Unique real upload root directories across all sites.
     *
     * @return string[]
     */
    private static function upload_roots() {
        $roots = array();
        $sites = is_multisite() ? get_sites(array('fields' => 'ids', 'number' => 0)) : array(get_current_blog_id());
        foreach ($sites as $site) {
            if (is_multisite()) {
                switch_to_blog((int) $site);
            }
            $upload = wp_get_upload_dir();
            if (is_multisite()) {
                restore_current_blog();
            }
            $base = empty($upload['basedir']) ? '' : realpath($upload['basedir']);
            if ($base && is_dir($base)) {
                $roots[$base] = true;
            }
        }
        return array_keys($roots);
    }

    /**
     * Count or delete stale temporary conversion files under one upload root.
     *
     * @param string                    $root   Upload directory root.
     * @param int                       $cutoff Unix timestamp cutoff.
     * @param bool                      $dry    Count without deleting.
     * @param array                     $seen   Already processed paths (by reference).
     * @param array{files:int,bytes:int} $result Running totals (by reference).
     */
    private static function cleanup_temp_in_root($root, $cutoff, $dry, array &$seen, array &$result) {
        try {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($files as $file) {
                if (!self::is_temp_file($file)) {
                    continue;
                }
                $name = $file->getPathname();
                if (isset($seen[$name]) || $file->getMTime() > $cutoff) {
                    continue;
                }
                $seen[$name] = true;
                $bytes       = (int) $file->getSize();
                if (!$dry) {
                    wp_delete_file_from_directory($name, $root);
                    clearstatcache(true, $name);
                    if (file_exists($name)) {
                        continue;
                    }
                }
                $result['files']++;
                $result['bytes'] += $bytes;
            }
        } catch (UnexpectedValueException $error) {
            return;
        }
    }

    /**
     * Whether a filesystem entry is a regular temporary conversion file.
     *
     * @param SplFileInfo $file Directory entry.
     * @return bool
     */
    private static function is_temp_file(SplFileInfo $file) {
        return !$file->isLink() && $file->isFile() && 1 === preg_match('/\.sps-tmp[A-Za-z0-9]{6}\.[a-z0-9]+$/', $file->getFilename());
    }

    /**
     * Explicit CLI cleanup: keep adopted copies beside the original pictures.
     *
     * @return true|WP_Error
     */
    private static function cleanup_compressx() {
        // Pictures skipped earlier whose file is back are converted first.
        $blocker = self::compressx_cleanup_blocker('convert');
        if ('' !== $blocker) {
            /* translators: %s: why the cleanup cannot run yet. */
            return new WP_Error('nextgen_compressx_busy', sprintf(__('%s No files were removed.', 'seoprostack'), $blocker));
        }
        $size = self::compressx_leftovers();
        if (is_wp_error($size)) {
            return $size;
        }
        $file = self::htaccess_path();
        if (!$file || is_link($file)) {
            return new WP_Error('nextgen_compressx_rules_path', __('The uploads rules file is not a regular file. No files were removed.', 'seoprostack'));
        }
        // Install our rules before removing the old ones, including on sites
        // whose conversion completed before this cleanup was available.
        self::sync_rules();
        $state = (array) get_site_option(self::RULES, array());
        if (!isset($state['status']) || !in_array($state['status'], array('written', 'nginx'), true)) {
            return new WP_Error('nextgen_compressx_serving', __('Replacement image rules could not be written. No files were removed.', 'seoprostack'));
        }
        if (!self::remove_compressx_block()) {
            return new WP_Error('nextgen_compressx_rules', __('The CompressX rules could not be removed. No files were removed.', 'seoprostack'));
        }
        $path = WP_CONTENT_DIR . '/compressx-nextgen';
        if (!is_dir($path)) {
            return true;
        }
        // WP_Filesystem_Direct needs no credentials. The preflight above
        // refuses symlinks, so recursive deletion cannot follow them outside.
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $filesystem = new WP_Filesystem_Direct(null);
        if (!$filesystem->delete($path, true)) {
            return new WP_Error('nextgen_compressx_delete', __('Some CompressX files could not be removed. Check folder permissions and run cleanup again.', 'seoprostack'));
        }
        return true;
    }

    /**
     * Clear the current site's schedule, marks and cached check.
     */
    private static function clear_site_state() {
        wp_clear_scheduled_hook(self::HOOK);
        delete_option(self::SYNCED);
        delete_option(self::RESTART);
        delete_transient(self::CHECK);
    }

    /**
     * Plugin deactivated: remove the rules (for this site, or for every
     * site when deactivated network-wide) and stop background batches.
     *
     * @param bool $network_wide Deactivated for the whole network.
     */
    public static function deactivate($network_wide = false) {
        if ($network_wide && is_multisite() && function_exists('get_sites')) {
            foreach ((array) get_sites(array('fields' => 'ids', 'number' => 0)) as $blog_id) {
                switch_to_blog((int) $blog_id);
                self::clear_site_state();
                restore_current_blog();
            }
        } else {
            self::clear_site_state();
        }
        $state = (array) get_site_option(self::RULES, array());
        $sites = isset($state['sites']) && is_array($state['sites']) ? $state['sites'] : array();
        unset($sites[get_current_blog_id()]);
        if ($network_wide || !is_multisite() || !$sites) {
            self::write_rules(array());
            delete_site_option(self::RULES);
            return;
        }
        update_site_option(self::RULES, array('sites' => $sites, 'status' => self::write_rules(self::rules_for($sites))));
    }

    /* --------------------------------------------------------------------- */
    /* Admin                                                                  */
    /* --------------------------------------------------------------------- */

    /**
     * On the network screen (multisite): one set of rules serves every site.
     *
     * @param string $key Setting key.
     */
    public static function network_panel($key) {
        if (self::KEY !== $key) {
            return;
        }
        echo '<div class="sps-panel-note"><p>' . esc_html__('Every site’s pictures are below the main site’s uploads folder, so one set of rules there serves the whole network, for the formats any site uses. Each site converts its own pictures.', 'seoprostack') . '</p></div>';
    }

    /**
     * Progress and how copies are sent, in the settings panel.
     *
     * @param string $key   Setting key.
     * @param array  $field Schema entry.
     */
    public static function panel_status($key, $field = array()) {
        if (self::KEY !== $key || !self::enabled()) {
            return;
        }
        echo '<div class="sps-panel-note">';
        if (!self::formats()) {
            echo '<p>' . esc_html__('No copies are made: turn on a format this server can make.', 'seoprostack') . '</p></div>';
            return;
        }

        $counts = self::counts();
        $text   = sprintf(
            /* translators: 1: pictures with copies, 2: all pictures */
            _n('%1$s of %2$s picture converted.', '%1$s of %2$s pictures converted.', $counts['total'], 'seoprostack'),
            number_format_i18n($counts['done']),
            number_format_i18n($counts['total'])
        );
        if ($counts['done'] < $counts['total']) {
            $text .= ' ' . __('The rest are converted in the background.', 'seoprostack');
            self::schedule();
        }
        echo '<p>' . esc_html($text) . '</p>';

        $leftovers = self::compressx_leftovers();
        if (is_wp_error($leftovers)) {
            echo '<p>' . esc_html($leftovers->get_error_message()) . '</p>';
        } elseif ($leftovers['files']) {
            /* translators: 1: number of leftover files, 2: their total size. */
            echo '<p>' . esc_html(sprintf(__('CompressX leftovers: %1$s files (%2$s). After conversion finishes on every site and CompressX is deactivated, remove them with WP-CLI: wp seoprostack convert-images --cleanup-compressx. Adopted copies are kept.', 'seoprostack'), number_format_i18n($leftovers['files']), size_format($leftovers['bytes'], 1))) . '</p>';
        }

        self::panel_delivery_status();
        echo '</div>';
    }

    /**
     * Render how converted copies are delivered (picture mode, Nginx, or .htaccess).
     */
    private static function panel_delivery_status() {
        $state  = (array) get_site_option(self::RULES, array());
        $status = isset($state['status']) ? (string) $state['status'] : '';
        $sites  = self::state_sites($state);
        if (self::picture_mode()) {
            self::picture_panel($status, $sites);
            return;
        }
        if (!self::covered()) {
            echo '<p>' . esc_html__('This site’s uploads folder is outside the main uploads folder, so browsers are sent the originals.', 'seoprostack') . '</p>';
            return;
        }
        if (self::is_nginx() || 'nginx' === $status) {
            echo '<p>' . esc_html__('Nginx does not read .htaccess files. So browsers get the copies, add these lines to the site’s Nginx configuration and reload Nginx:', 'seoprostack') . '</p>';
            echo '<pre class="sps-code">' . esc_html(self::nginx_rules()) . '</pre>';
            return;
        }
        if ('written' === $status) {
            self::panel_htaccess_status($sites);
            return;
        }
        self::panel_unwritable_htaccess($sites);
    }

    /**
     * Extract the recorded sites map from the rules state option.
     *
     * @param array $state Rules state option value.
     * @return array
     */
    private static function state_sites(array $state) {
        return isset($state['sites']) && is_array($state['sites']) ? $state['sites'] : array();
    }

    /**
     * Render the .htaccess test-request result when rules are written.
     *
     * @param array $sites Sites using the rules.
     */
    private static function panel_htaccess_status(array $sites) {
        $check = self::check_rules($sites);
        if ('original' === $check) {
            echo '<p>' . esc_html__('The rules are in the uploads folder’s .htaccess file, but a test request for a converted picture got the original, so browsers are sent the originals.', 'seoprostack') . ' ' . esc_html(self::retry_advice('mod_rewrite and mod_headers')) . '</p>';
            return;
        }
        if ('copy' === $check) {
            echo '<p>' . esc_html__('Browsers get the copies through rules in the uploads folder’s .htaccess file. A test request got a copy.', 'seoprostack') . '</p>';
            return;
        }
        echo '<p>' . esc_html__('Browsers get the copies through rules in the uploads folder’s .htaccess file.', 'seoprostack') . '</p>';
    }

    /**
     * Render manual .htaccess instructions when the file could not be written.
     *
     * @param array $sites Sites using the rules.
     */
    private static function panel_unwritable_htaccess(array $sites) {
        $fallback_sites = $sites ? $sites : array(get_current_blog_id() => self::site_rules());
        echo '<p>' . esc_html__('The uploads folder’s .htaccess file could not be changed. So browsers get the copies, add these lines to it:', 'seoprostack') . '</p>';
        echo '<pre class="sps-code">' . esc_html('# BEGIN ' . self::MARKER . "\n" . implode("\n", self::rules_for($fallback_sites)) . "\n# END " . self::MARKER) . '</pre>';
    }

    /**
     * How copies are sent, in the settings panel, with Copies at their own
     * addresses on.
     *
     * @param string $status Rules status (written, nginx, unwritable, removed).
     * @param array  $sites  Sites using the rules (site ID => flags).
     */
    private static function picture_panel($status, array $sites) {
        echo '<p>' . esc_html__('Pages name each picture’s copies in a <picture> tag, so every address always sends the same file and CDNs can cache pictures.', 'seoprostack') . '</p>';
        if (self::is_nginx() || 'nginx' === $status) {
            echo '<p>' . esc_html__('If Nginx sends AVIF copies with the wrong type, add these lines to the site’s Nginx configuration and reload Nginx. Lines added earlier that choose the copy by the Accept header are no longer needed.', 'seoprostack') . '</p>';
            echo '<pre class="sps-code">' . esc_html(self::nginx_rules()) . '</pre>';
        } elseif ($sites && !self::all_pictures($sites)) {
            echo '<p>' . esc_html__('Other sites on the network still get copies at the originals’ addresses, so the shared rules in the uploads folder still choose by the Accept header.', 'seoprostack') . '</p>';
        } elseif ('written' === $status && 'original' === self::check_rules($sites)) {
            echo '<p>' . esc_html__('A test request for a copy did not come back as AVIF or WebP, so browsers may not show it.', 'seoprostack') . ' ' . esc_html(self::retry_advice('mod_mime')) . '</p>';
        }
    }

    /**
     * What to do when a rules check fails.
     *
     * @param string $modules Apache modules the rules need.
     * @return string
     */
    private static function retry_advice($modules) {
        if (self::is_litespeed()) {
            return __('LiteSpeed keeps .htaccess rules in memory: restart LiteSpeed in your hosting panel, or ask your host to. Checked again in a few minutes.', 'seoprostack');
        }
        /* translators: %s: Apache module names, such as mod_rewrite and mod_headers. */
        return sprintf(__('Check that the server reads .htaccess files in the uploads folder and has %s, or ask your host. Checked again in a few minutes.', 'seoprostack'), $modules);
    }

    /**
     * Sizes of the copies in the attachment details.
     *
     * @param array   $fields Fields.
     * @param WP_Post $post   Attachment.
     * @return array
     */
    public static function attachment_field($fields, $post) {
        if (!in_array(get_post_mime_type($post), self::source_types(), true)) {
            return $fields;
        }
        $file   = get_attached_file($post->ID);
        $name   = $file ? wp_basename($file) : '';
        $record = get_post_meta($post->ID, self::META, true);
        if (self::signature() !== get_post_meta($post->ID, self::DONE, true)) {
            $text = __('Waiting to be converted.', 'seoprostack');
        } elseif (!is_array($record) || empty($record['files'][$name])) {
            $text = __('None made.', 'seoprostack');
        } else {
            $parts = array();
            foreach ($record['files'][$name] as $format => $bytes) {
                $label = strtoupper($format);
                if ($bytes > 0) {
                    $parts[] = sprintf('%1$s %2$s', $label, size_format($bytes, 1));
                } elseif (0 === $bytes) {
                    /* translators: %s: format */
                    $parts[] = sprintf(__('%s not smaller', 'seoprostack'), $label);
                } else {
                    /* translators: %s: format */
                    $parts[] = sprintf(__('%s failed', 'seoprostack'), $label);
                }
            }
            $original = isset($record['sources'][$name]) ? (int) $record['sources'][$name] : 0;
            /* translators: 1: list of copies, 2: original file size */
            $text = sprintf(__('%1$s (original %2$s)', 'seoprostack'), implode(', ', $parts), size_format($original, 1));
        }
        $fields['seoprostack_nextgen'] = array(
            'label' => __('WebP and AVIF', 'seoprostack'),
            'input' => 'html',
            'html'  => '<span class="sps-nextgen">' . esc_html($text) . '</span>',
        );
        return $fields;
    }

    /**
     * Bulk action on Media → Library (list view).
     *
     * @param array $actions Bulk actions.
     * @return array
     */
    public static function bulk_action($actions) {
        if (self::formats()) {
            $actions[self::BULK] = __('Make WebP and AVIF copies', 'seoprostack');
        }
        return $actions;
    }

    /**
     * Make copies of the chosen pictures now.
     *
     * @param string $redirect Where to go afterwards.
     * @param string $action   Bulk action.
     * @param int[]  $ids      Attachment IDs.
     * @return string
     */
    public static function handle_bulk($redirect, $action, $ids) {
        if (self::BULK !== $action) {
            return $redirect;
        }
        $ids    = array_values(array_filter(array_map('absint', (array) $ids), function ($id) {
            return current_user_can('edit_post', $id);
        }));
        $start  = microtime(true);
        $counts = array('sps_nextgen_done' => 0, 'sps_nextgen_left' => 0);
        foreach ($ids as $i => $id) {
            if (!self::more_time($start, self::BUDGET)) {
                $counts['sps_nextgen_left'] = count($ids) - $i;
                break;
            }
            if (!is_wp_error(self::convert_attachment($id))) {
                $counts['sps_nextgen_done']++;
            }
        }
        if ($counts['sps_nextgen_left']) {
            // Those left are still waiting, so background batches do them.
            self::schedule();
        }
        return add_query_arg($counts, remove_query_arg(array('sps_nextgen_done', 'sps_nextgen_left'), $redirect));
    }

    /**
     * Result notice on Media → Library.
     */
    public static function notice() {
        if (!isset($_GET['sps_nextgen_done'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            return;
        }
        $done = absint(wp_unslash($_GET['sps_nextgen_done'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $left = isset($_GET['sps_nextgen_left']) ? absint(wp_unslash($_GET['sps_nextgen_left'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        /* translators: %d: number of pictures */
        $text = sprintf(_n('%d picture converted.', '%d pictures converted.', $done, 'seoprostack'), $done);
        if ($left) {
            /* translators: %d: number of pictures */
            $text .= ' ' . sprintf(_n('%d more will be converted in the background.', '%d more will be converted in the background.', $left, 'seoprostack'), $left);
        }
        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($text));
    }

    /**
     * Drop the notice arguments from the address after showing them.
     *
     * @param string[] $args Query arguments.
     * @return string[]
     */
    public static function removable_query_args($args) {
        return array_merge($args, array('sps_nextgen_done', 'sps_nextgen_left'));
    }

    /**
     * Make WebP and AVIF copies of every picture now.
     *
     * ## OPTIONS
     *
     * [--force]
     * : Make every copy again. Not needed after changing the quality: copies
     * made with other quality settings are made again anyway.
     *
     * [--dry-run]
     * : Say how many pictures are waiting.
     *
     * [--cleanup-compressx]
     * : Delete CompressX leftovers after conversion finishes on every site.
     * Pictures skipped earlier because their file was missing are converted
     * first. When it cannot run, it says why. Combine with --dry-run to show
     * the leftovers' count and size, and what would stop it, without changes.
     *
     * [--cleanup-temp]
     * : Delete leftover temporary files (named like picture.jpg.sps-tmpAbC123.avif)
     * from failed copies made by earlier versions. Only files with this
     * plugin's own temporary name and older than an hour are removed; links
     * are not followed. Combine with --dry-run to count them without deleting.
     *
     * ## EXAMPLES
     *
     *     wp seoprostack convert-images
     *     wp seoprostack convert-images --force
     *     wp seoprostack convert-images --cleanup-temp --dry-run
     *
     * @param array $args  Positional arguments.
     * @param array $assoc Options.
     */
    public static function cli($args, $assoc) {
        if (isset($assoc['cleanup-temp'])) {
            $dry   = isset($assoc['dry-run']);
            $found = self::cleanup_temp($dry);
            WP_CLI::success(sprintf(
                $dry ? 'Temporary files found: %d (%s). Nothing changed.' : 'Temporary files removed: %d (%s).',
                $found['files'],
                size_format($found['bytes'], 1)
            ));
            return;
        }
        if (isset($assoc['cleanup-compressx'])) {
            self::cli_cleanup_compressx($assoc);
            return;
        }
        if (!self::formats()) {
            WP_CLI::error('No format to make: turn on WebP or AVIF copies, or check server support.');
        }
        $force = !empty($assoc['force']);
        if (!empty($assoc['dry-run'])) {
            $counts = self::counts();
            WP_CLI::success(sprintf('%d of %d pictures are waiting.', $force ? $counts['total'] : $counts['total'] - $counts['done'], $counts['total']));
            return;
        }
        if ($force) {
            delete_metadata('post', 0, self::DONE, '', true);
        }
        $counts = array('converted' => 0, 'failed' => 0);
        // Pictures that stay waiting after an error (removed files that could
        // not be brought back, or sizes that changed while converting) are
        // tried once a run, so the loop ends; a later run tries them again.
        $passed = array();
        while ($ids = array_diff(self::waiting(50 + count($passed)), $passed)) {
            self::cli_convert_batch($ids, $force, $passed, $counts);
            wp_cache_flush_runtime();
        }
        WP_CLI::success(sprintf('%d pictures converted; %d copies could not be made.', $counts['converted'], $counts['failed']));
    }

    /**
     * Handle WP-CLI --cleanup-compressx mode.
     *
     * @param array $assoc CLI options.
     */
    private static function cli_cleanup_compressx(array $assoc) {
        if (isset($assoc['force'])) {
            WP_CLI::error('Run conversion with --force separately before cleanup.');
        }
        if (isset($assoc['dry-run'])) {
            $size = self::compressx_leftovers();
            if (is_wp_error($size)) {
                WP_CLI::error($size->get_error_message());
                return;
            }
            $blocker = self::compressx_cleanup_blocker('check');
            if ('' !== $blocker) {
                WP_CLI::warning('The cleanup would stop: ' . $blocker);
            }
            WP_CLI::success(sprintf('CompressX leftovers: %d files (%s). Nothing changed.', $size['files'], size_format($size['bytes'], 1)));
            return;
        }
        $result = self::cleanup_compressx();
        if (is_wp_error($result)) {
            WP_CLI::error($result->get_error_message());
        }
        WP_CLI::success('CompressX leftovers removed. Adopted WebP and AVIF copies were kept.');
    }

    /**
     * Convert one batch of attachment IDs for WP-CLI and update counters.
     *
     * @param int[]                              $ids    Attachment IDs.
     * @param bool                               $force  Force reconversion.
     * @param int[]                              $passed Skipped/errored IDs (by reference).
     * @param array{converted:int,failed:int}    $counts Running totals (by reference).
     */
    private static function cli_convert_batch(array $ids, $force, array &$passed, array &$counts) {
        foreach ($ids as $id) {
            $record = self::convert_attachment($id, $force);
            if (is_wp_error($record)) {
                // A skipped picture is marked done and does not come back.
                if ('nextgen_not_image' !== $record->get_error_code()) {
                    $passed[] = $id;
                }
                if ('nextgen_changed' === $record->get_error_code()) {
                    WP_CLI::warning(sprintf('%d: %s', $id, $record->get_error_message()));
                }
                continue;
            }
            $counts['converted']++;
            foreach ($record['files'] as $name => $formats) {
                if (in_array(-1, $formats, true)) {
                    $counts['failed']++;
                    WP_CLI::warning(sprintf('%d: a copy of %s could not be made.', $id, $name));
                }
            }
        }
    }
}
