<?php
/**
 * Watermark pictures.
 *
 * Lays the site icon, the site logo or a chosen picture over pictures, faintly
 * (30% by default) in a corner, sized as a share of each picture:
 * - new uploads are marked after WordPress has made every size (and after
 *   Resize large uploads), including WordPress 7.1 uploads that the browser
 *   processes, which are marked when the browser has sent its sizes;
 * - the file, the original WordPress keeps for big pictures and every size
 *   large enough are marked; small sizes such as thumbnails are left alone;
 * - an unmarked copy of the original is kept in a folder with a random name
 *   in uploads, so the watermark can be removed, or added again with new
 *   settings, from Media → Library or with `wp seoprostack watermark-images`.
 *
 * Replaces "Easy Watermark" and imports its image watermark.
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

class SEOProStack_Watermark_Images extends SEOProStack_Feature {

    const KEY = 'watermark_images';

    /** Post meta: files marked (name => bytes), kept original and its name. */
    const META = '_seoprostack_watermark';

    /**
     * Post meta: '1' when a picture is never to be marked ("Never watermark"
     * in its details), such as a site's own page photographs. Code that adds
     * such pictures may set it too.
     */
    const SKIP_META = '_seoprostack_watermark_skip';

    /**
     * Post meta: a new upload's mark was queued because a media batch held
     * the lease. Media in cloud storage waits for it, so the batch cannot
     * publish the clean files first.
     */
    const QUEUED_META = '_seoprostack_watermark_queued';

    /**
     * Post meta, one row per claim: "{expiry} {token}" while a batch runner
     * or a new upload's request marks the picture outside the media lease.
     * Media in cloud storage, WebP and AVIF images and other markers leave
     * it alone meanwhile; a claim left by a PHP that stopped expires.
     */
    const CLAIM_META = '_seoprostack_watermark_claim';

    /** Seconds a claim lasts. */
    const CLAIM_TTL = 600;

    /** Option prefix of the background batch's runner slots (1 to runners()). */
    const SLOT = 'seoprostack_watermark_slot_';

    /** Option: name of the folder in uploads that holds the originals. */
    const DIR_OPTION = 'seoprostack_watermark_dir';

    /** Option: resumable newest-first CLI scan, bound to its mark and scope. */
    const CURSOR = 'seoprostack_watermark_cursor';

    const ACTION = 'seoprostack_watermark_image';

    const BULK_ADD = 'seoprostack_watermark_add';

    const BULK_REMOVE = 'seoprostack_watermark_remove';

    /** Cron hook: take the mark off product pictures (retried while a batch runs). */
    const PRODUCTS_HOOK = 'seoprostack_watermark_unmark_products';

    /** Post types whose pictures Leave product pictures unmarked covers. */
    const PRODUCT_TYPES = array('fluent-products', 'product', 'product_variation');

    /** Post meta naming a product's pictures: featured image and galleries. */
    const PRODUCT_KEYS = array('_thumbnail_id', '_product_image_gallery', 'fluent-products-gallery-image');

    /**
     * Product pictures' IDs (as keys) for this request, or null until read.
     *
     * @var array<int,true>|null
     */
    private static $product_pictures = null;

    /** Seconds a bulk action or background batch part may run. */
    const BUDGET = 20;

    /** Most failed picture IDs kept for a notice and retry. */
    const FAILED_LIMIT = 100;

    /** Option: the background batch in progress, or the last one. */
    const JOB = 'seoprostack_watermark_job';

    /** WP-Cron hook for background batches. */
    const HOOK = 'seoprostack_watermark_batch';

    /** admin-post.php action and nonce action of whole-library batches. */
    const JOB_ACTION = 'seoprostack_watermark_job';

    /** Picture types that can be marked. */
    const TYPES = array('image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif');

    /** Query arguments of the result notice. */
    const COUNTS = array('sps_wm_added', 'sps_wm_removed', 'sps_wm_skipped', 'sps_wm_unmarked', 'sps_wm_failed', 'sps_wm_left', 'sps_wm_queued');

    /**
     * Set while this class regenerates sizes, so they are not marked.
     *
     * @var bool
     */
    private static $lock = false;

    /**
     * Whether this request's upload is processed by the browser (WordPress
     * 7.1): it is marked when the browser has sent its sizes.
     *
     * @var bool
     */
    private static $client_processed = false;

    /**
     * Whether this request records the sizes the browser made.
     *
     * @var bool
     */
    private static $finalizing = false;

    /**
     * During a Customizer crop of a marked picture: its ID (0 otherwise).
     *
     * @var int
     */
    private static $crop_id = 0;

    /**
     * The clean copy WordPress crops instead of that picture's file.
     *
     * @var string
     */
    private static $crop_path = '';

    /**
     * This request's claims: attachment ID => token (claim()).
     *
     * @var array<int,string>
     */
    private static $claims = array();

    /**
     * This request's new uploads, claimed when inserted until their mark is
     * done (claim_upload()): attachment ID => token.
     *
     * @var array<int,string>
     */
    private static $upload_claims = array();

    /**
     * The batch as last read from the database for queue checks, and when.
     *
     * @var array{at:float,job:array}
     */
    private static $job_read = array('at' => 0.0, 'job' => array());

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
                'label'       => __('Watermark pictures', 'seoprostack'),
                'description' => __('Add your site icon, logo or another picture faintly to a corner of pictures as they are uploaded. An unmarked copy is kept, so a watermark can be removed. Existing pictures are marked from Media → Library, or all at once in the background from here.', 'seoprostack'),
                'replaces'    => array('easy-watermark' => 'Easy Watermark'),
            ),
            'watermark_images_mark' => array(
                'type'        => 'select',
                'default'     => 'icon',
                'parent'      => self::KEY,
                'label'       => __('Watermark', 'seoprostack'),
                'description' => __('A picture with a transparent background works best.', 'seoprostack'),
                'options'     => array(
                    'icon'  => __('Site icon', 'seoprostack'),
                    'logo'  => __('Site logo', 'seoprostack'),
                    'image' => __('A picture you choose', 'seoprostack'),
                ),
            ),
            'watermark_images_image' => array(
                'type'        => 'media',
                'default'     => 0,
                'parent'      => self::KEY,
                'label'       => __('Picture', 'seoprostack'),
                'description' => __('Used when Watermark is “A picture you choose”.', 'seoprostack'),
            ),
            'watermark_images_position' => array(
                'type'    => 'select',
                'default' => 'bottom-right',
                'parent'  => self::KEY,
                'label'   => __('Position', 'seoprostack'),
                'options' => array(
                    'top-left'     => __('Top left', 'seoprostack'),
                    'top'          => __('Top middle', 'seoprostack'),
                    'top-right'    => __('Top right', 'seoprostack'),
                    'left'         => __('Middle left', 'seoprostack'),
                    'center'       => __('Middle', 'seoprostack'),
                    'right'        => __('Middle right', 'seoprostack'),
                    'bottom-left'  => __('Bottom left', 'seoprostack'),
                    'bottom'       => __('Bottom middle', 'seoprostack'),
                    'bottom-right' => __('Bottom right', 'seoprostack'),
                ),
            ),
            'watermark_images_size' => array(
                'type'        => 'int',
                'default'     => 10,
                'min'         => 2,
                'max'         => 100,
                'unit'        => '%',
                'parent'      => self::KEY,
                'label'       => __('Size', 'seoprostack'),
                'description' => __('Largest width and height of the watermark, as a share of the picture’s width and height.', 'seoprostack'),
            ),
            'watermark_images_margin' => array(
                'type'        => 'int',
                'default'     => 3,
                'min'         => 0,
                'max'         => 25,
                'unit'        => '%',
                'parent'      => self::KEY,
                'label'       => __('Distance from the edge', 'seoprostack'),
                'description' => __('As a share of the picture’s shorter side.', 'seoprostack'),
            ),
            'watermark_images_opacity' => array(
                'type'        => 'int',
                'default'     => 30,
                'min'         => 5,
                'max'         => 100,
                'unit'        => '%',
                'parent'      => self::KEY,
                'label'       => __('Opacity', 'seoprostack'),
                'description' => __('100 is solid.', 'seoprostack'),
            ),
            'watermark_images_min' => array(
                'type'        => 'int',
                'default'     => 400,
                'min'         => 0,
                'max'         => 10000,
                'unit'        => 'px',
                'parent'      => self::KEY,
                'label'       => __('Leave pictures smaller than', 'seoprostack'),
                'description' => __('Measured on the shorter side, for each size WordPress makes, so thumbnails stay clean. Files with “nowatermark” in the name are always left alone.', 'seoprostack'),
            ),
            'watermark_images_new' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Mark new uploads', 'seoprostack'),
                'description' => __('Turn off to mark only the pictures you choose in Media → Library.', 'seoprostack'),
            ),
            // Off: it takes marks off pictures a site has already marked.
            'watermark_images_products' => array(
                'type'        => 'bool',
                'default'     => false,
                'parent'      => self::KEY,
                'label'       => __('Leave product pictures unmarked', 'seoprostack'),
                'description' => __('For shop pictures that already carry your brand. Pictures used as a FluentCart or WooCommerce product’s image, gallery or variation picture, or uploaded on a product’s screen, are not marked. Turning this on takes the mark off product pictures already marked, from their kept originals, in the background; so does adding a marked picture to a product later.', 'seoprostack'),
            ),
            'watermark_images_keep' => array(
                'type'        => 'bool',
                'default'     => true,
                'parent'      => self::KEY,
                'label'       => __('Keep unmarked originals', 'seoprostack'),
                'description' => __('Needed to remove a watermark, or add it again with new settings. Kept in a hidden folder in uploads. Pictures marked while this is off cannot be unmarked.', 'seoprostack'),
            ),
        );
    }

    /**
     * Import Easy Watermark's first image watermark (text watermarks are not
     * supported), and switch on while Easy Watermark is active with one that
     * is added to uploads.
     *
     * @param array $options      Stored settings.
     * @param int   $from_version Stored settings version.
     * @return array
     */
    public static function migrate(array $options, $from_version) {
        $chosen = self::find_easy_watermark_image();
        if (null === $chosen) {
            return $options;
        }

        if (isset(self::active_plugins()['easy-watermark']) && !empty($chosen['auto_add'])) {
            $options = self::import_setting($options, self::KEY, true);
        }
        $options = self::import_setting($options, 'watermark_images_mark', 'image');
        $options = self::import_setting($options, 'watermark_images_image', (int) $chosen['attachment_id']);
        $options = self::import_setting($options, 'watermark_images_new', !empty($chosen['auto_add']));
        if (isset($chosen['opacity']) && is_numeric($chosen['opacity'])) {
            $options = self::import_setting($options, 'watermark_images_opacity', (int) $chosen['opacity']);
        }
        if (!empty($chosen['alignment']) && is_string($chosen['alignment'])) {
            $options = self::import_setting($options, 'watermark_images_position', $chosen['alignment']);
        }
        // Scaled to the picture: its scale is a share of the picture's width
        // or height, as here. Unscaled watermarks keep the default size.
        if (isset($chosen['scaling_mode'], $chosen['scale']) && 'none' !== $chosen['scaling_mode'] && is_numeric($chosen['scale'])) {
            $options = self::import_setting($options, 'watermark_images_size', (int) $chosen['scale']);
        }
        $settings = get_option('easy-watermark-settings', null);
        if (is_array($settings) && isset($settings['backup']['backup'])) {
            $options = self::import_setting($options, 'watermark_images_keep', (bool) $settings['backup']['backup']);
        }
        return $options;
    }

    /**
     * Find the preferred Easy Watermark image watermark post, if any.
     *
     * @return array|null
     */
    private static function find_easy_watermark_image() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off import; the post type is not registered while Easy Watermark is inactive.
        $rows   = $wpdb->get_col("SELECT post_content FROM {$wpdb->posts} WHERE post_type = 'watermark' AND post_status = 'publish' ORDER BY ID");
        $chosen = null;
        foreach ((array) $rows as $content) {
            $params = json_decode((string) $content, true);
            if (!is_array($params) || !isset($params['type']) || 'image' !== $params['type'] || empty($params['attachment_id'])) {
                continue;
            }
            if (null === $chosen || (!empty($params['auto_add']) && empty($chosen['auto_add']))) {
                $chosen = $params;
            }
        }
        return $chosen;
    }

    /**
     * Register hooks.
     */
    public static function boot() {
        // Also when switched off: kept originals must not outlive their
        // pictures, and watermarks can still be removed.
        add_action('delete_attachment', array(__CLASS__, 'forget'));
        foreach (array('site_icon', 'site_logo', 'theme_mods_' . get_option('stylesheet')) as $option) {
            add_action('update_option_' . $option, array(__CLASS__, 'site_image_option_updated'), 10, 3);
            add_action('add_option_' . $option, array(__CLASS__, 'site_image_option_added'), 10, 2);
        }
        add_action('seoprostack_settings_changed', array(__CLASS__, 'social_image_chosen'), 10, 2);
        add_action('seoprostack_watermark_restore_chosen', array(__CLASS__, 'restore_chosen_image'), 10, 2);
        add_action('added_post_meta', array(__CLASS__, 'site_image_context'), 10, 4);
        add_action('updated_post_meta', array(__CLASS__, 'site_image_context'), 10, 4);
        add_action('seoprostack_settings_changed', array(__CLASS__, 'products_setting_changed'), 10, 2);
        add_action(self::PRODUCTS_HOOK, array(__CLASS__, 'unmark_products'));
        add_action('added_post_meta', array(__CLASS__, 'product_picture_meta'), 10, 4);
        add_action('updated_post_meta', array(__CLASS__, 'product_picture_meta'), 10, 4);
        // Also when switched off, so watermarks can still be removed.
        add_action(self::HOOK, array(__CLASS__, 'run_batch'));
        if (is_admin()) {
            add_action('admin_notices', array(__CLASS__, 'site_image_notice'));
            // Before WordPress's own handler (priority 1) crops the file.
            add_action('wp_ajax_crop-image', array(__CLASS__, 'site_image_crop'), 0);
            add_action('load-upload.php', array(__CLASS__, 'library_hooks'));
            add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle_one'));
            add_action('admin_post_' . self::JOB_ACTION, array(__CLASS__, 'handle_job'));
            add_action('wp_ajax_seoprostack_watermark_progress', array(__CLASS__, 'ajax_progress'));
            add_filter('attachment_fields_to_edit', array(__CLASS__, 'details_field'), 10, 2);
            add_filter('attachment_fields_to_edit', array(__CLASS__, 'skip_field'), 11, 2);
            add_filter('attachment_fields_to_save', array(__CLASS__, 'save_skip_field'), 10, 2);
            add_action('seoprostack_setting_panel', array(__CLASS__, 'panel_status'), 10, 2);
        }
        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('seoprostack watermark-images', array(__CLASS__, 'cli'));
        }

        if (!self::enabled()) {
            return;
        }
        add_filter('rest_request_before_callbacks', array(__CLASS__, 'note_client_processing'), 10, 3);
        add_action('add_attachment', array(__CLASS__, 'claim_upload'));
        // After Resize large uploads (90), which may delete the original.
        add_filter('wp_generate_attachment_metadata', array(__CLASS__, 'after_generate'), 95, 3);
    }

    /**
     * Restore newly assigned site images after their option has been saved.
     * Theme-mod options also cover direct option writes, without acting on
     * unsaved Customizer previews or changing a theme-mod filter's value.
     *
     * @param mixed  $old_value Previous option value.
     * @param mixed  $value     Saved option value.
     * @param string $option    Option name.
     */
    public static function site_image_option_updated($old_value, $value, $option) {
        if (in_array($option, array('site_icon', 'site_logo'), true)) {
            self::restore_site_image((int) $value);
            return;
        }
        if (!is_array($value)) {
            return;
        }
        foreach (array('custom_logo', 'mobile_logo') as $key) {
            if (!empty($value[$key]) && (!is_array($old_value) || !isset($old_value[$key]) || $value[$key] !== $old_value[$key])) {
                self::restore_site_image((int) $value[$key]);
            }
        }
    }

    /**
     * A newly chosen Default social image is the site's own artwork: take any
     * mark off (from the kept original) and tick Never watermark. A removal
     * that fails is reported in the admin notice, not fatal.
     *
     * @param array $old Previous settings.
     * @param array $new Current settings.
     */
    public static function social_image_chosen($old, $new) {
        $id = isset($new['rank_math_social_image']) ? absint($new['rank_math_social_image']) : 0;
        if ($id <= 0 || $id === absint($old['rank_math_social_image'] ?? 0) || !wp_attachment_is_image($id)) {
            return;
        }
        // Excluded whether or not a record exists yet, so a runner past its
        // unmarkable() check cannot be followed by a new mark unnoticed.
        update_post_meta($id, self::SKIP_META, '1');
        self::restore_chosen_image($id, 0);
    }

    /**
     * Take the mark off the chosen Default social image; while a runner holds
     * its marking claim, try again shortly and read the record afresh.
     *
     * @param int $id      Attachment ID.
     * @param int $attempt Retries made so far.
     */
    public static function restore_chosen_image($id, $attempt = 0) {
        $id = (int) $id;
        wp_cache_delete($id, 'post_meta');
        // No retry cap: a claim expires by itself (CLAIM_TTL), and a pending
        // restoration must never be dropped while one is live.
        if (self::live_claims($id, self::$claims[$id] ?? '')) {
            wp_schedule_single_event(time() + 30, 'seoprostack_watermark_restore_chosen', array($id, (int) $attempt + 1));
            return;
        }
        self::restore_site_image($id);
    }

    /**
     * Whether Leave product pictures unmarked is on.
     *
     * @return bool
     */
    public static function products_left() {
        return (bool) SEOProStack_Settings::get('watermark_images_products');
    }

    /**
     * Whether a picture is a product's: its image, gallery or variation
     * picture in FluentCart or WooCommerce, or uploaded on a product's screen.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    public static function product_picture($attachment_id) {
        return isset(self::product_pictures()[(int) $attachment_id]);
    }

    /**
     * Every product picture's ID, read once per request.
     *
     * @return array<int,true>
     */
    private static function product_pictures() {
        if (null !== self::$product_pictures) {
            return self::$product_pictures;
        }
        global $wpdb;
        $types = implode(', ', array_fill(0, count(self::PRODUCT_TYPES), '%s'));
        $keys  = implode(', ', array_fill(0, count(self::PRODUCT_KEYS), '%s'));
        $ids   = array();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one read of every product's pictures per request; placeholders built from constants.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_key, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type IN ($types) AND m.meta_key IN ($keys)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            array_merge(self::PRODUCT_TYPES, self::PRODUCT_KEYS)
        ));
        foreach ((array) $rows as $row) {
            foreach (self::picture_ids($row->meta_key, maybe_unserialize($row->meta_value)) as $id) {
                $ids[$id] = true;
            }
        }
        $uploaded = $wpdb->get_col($wpdb->prepare(
            "SELECT a.ID FROM {$wpdb->posts} a JOIN {$wpdb->posts} p ON p.ID = a.post_parent WHERE a.post_type = 'attachment' AND p.post_type IN ($types)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            self::PRODUCT_TYPES
        ));
        if (defined('FLUENTCART_VERSION')) {
            // A variation's own picture; the table exists only with FluentCart.
            $suppress  = $wpdb->suppress_errors(true);
            $variation = $wpdb->get_col("SELECT DISTINCT media_id FROM {$wpdb->prefix}fct_product_variations WHERE media_id > 0");
            $wpdb->suppress_errors($suppress);
            $uploaded = array_merge((array) $uploaded, (array) $variation);
        }
        // phpcs:enable
        foreach ((array) $uploaded as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        self::$product_pictures = $ids;
        return $ids;
    }

    /**
     * The attachment IDs a product meta value names.
     *
     * @param string $key   Meta key (one of PRODUCT_KEYS).
     * @param mixed  $value Meta value, unserialized.
     * @return int[]
     */
    private static function picture_ids($key, $value) {
        if ('fluent-products-gallery-image' === $key) {
            $ids = array();
            foreach ((array) $value as $item) {
                if (is_array($item) && isset($item['id'])) {
                    $ids[] = (int) $item['id'];
                }
            }
        } elseif ('_product_image_gallery' === $key) {
            $ids = array_map('intval', explode(',', (string) $value));
        } else {
            $ids = array(is_scalar($value) ? (int) $value : 0);
        }
        return array_values(array_filter($ids, function ($id) {
            return $id > 0;
        }));
    }

    /**
     * Leave product pictures unmarked was turned on: take the mark off the
     * product pictures already marked.
     *
     * @param array $old Previous settings.
     * @param array $new Current settings.
     */
    public static function products_setting_changed($old, $new) {
        if (!empty($new['watermark_images_products']) && empty($old['watermark_images_products'])) {
            self::unmark_products();
        }
    }

    /**
     * A product's image or gallery changed: a marked picture added to it
     * loses its mark, in the background so the product saves at once.
     *
     * @param int    $meta_id   Meta row ID.
     * @param int    $object_id Post ID.
     * @param string $key       Meta key.
     * @param mixed  $value     Saved value.
     */
    public static function product_picture_meta($meta_id, $object_id, $key, $value) {
        if (!in_array($key, self::PRODUCT_KEYS, true) || !self::products_left() || !in_array(get_post_type((int) $object_id), self::PRODUCT_TYPES, true)) {
            return;
        }
        self::$product_pictures = null;
        foreach (self::picture_ids($key, maybe_unserialize($value)) as $id) {
            if (self::record($id)) {
                if (!wp_next_scheduled(self::PRODUCTS_HOOK)) {
                    wp_schedule_single_event(time(), self::PRODUCTS_HOOK);
                }
                return;
            }
        }
    }

    /**
     * Queue the removal of the mark from every marked product picture; while
     * another batch runs, try again in five minutes.
     */
    public static function unmark_products() {
        if (!self::products_left()) {
            return;
        }
        global $wpdb;
        self::$product_pictures = null;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- marked pictures, read once when the setting is turned on or a product changes.
        $marked = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META));
        $ids    = array();
        foreach (array_map('intval', (array) $marked) as $id) {
            if (self::product_picture($id) && self::record($id)) {
                $ids[] = $id;
            }
        }
        if ($ids && !self::queue('remove', $ids) && !wp_next_scheduled(self::PRODUCTS_HOOK)) {
            wp_schedule_single_event(time() + 300, self::PRODUCTS_HOOK);
        }
    }

    /**
     * First assignments use add_option(), not update_option()'s update hook.
     *
     * @param string $option Option name.
     * @param mixed  $value  Saved option value.
     */
    public static function site_image_option_added($option, $value) {
        self::site_image_option_updated(null, $value, $option);
    }

    /**
     * An uploaded attachment can receive its Customizer context later.
     *
     * @param int    $meta_id       Meta row ID.
     * @param int    $attachment_id Attachment ID.
     * @param string $key           Meta key.
     * @param mixed  $value         Saved context.
     */
    public static function site_image_context($meta_id, $attachment_id, $key, $value) {
        if ('_wp_attachment_context' === $key && is_scalar($value) && '' !== (string) $value) {
            self::restore_site_image((int) $attachment_id);
        }
    }

    /**
     * The Customizer crops a site icon or logo into a new attachment from
     * the chosen picture's file (wp_ajax_crop_image(), which runs next), so
     * a marked picture would pass its mark to the cropped copy, which has no
     * record to remove it from. Crop from a clean copy of the kept original
     * instead, at the size of the attached file the crop box was drawn on;
     * the chosen picture itself stays marked. Same checks as WordPress's
     * handler, before anything is read.
     */
    public static function site_image_crop() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked below, before anything is read.
        $attachment_id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $context       = isset($_POST['context']) ? sanitize_key(wp_unslash($_POST['context'])) : '';
        // phpcs:enable
        if (!$attachment_id || '' === $context || !self::record($attachment_id)) {
            return;
        }
        if (!current_user_can('edit_post', $attachment_id) || !check_ajax_referer('image_editor-' . $attachment_id, 'nonce', false)) {
            return;
        }
        $clean = self::crop_source($attachment_id);
        if (is_wp_error($clean)) {
            self::site_image_failed($attachment_id, $clean);
            return;
        }
        self::$crop_id   = $attachment_id;
        self::$crop_path = $clean;
        register_shutdown_function(array(__CLASS__, 'crop_cleanup'), dirname($clean));
        add_filter('get_attached_file', array(__CLASS__, 'crop_attached_file'), 99, 2);
        add_filter('wp_create_file_in_uploads', array(__CLASS__, 'crop_file_in_uploads'), 1, 2);
    }

    /**
     * A clean copy of a marked picture's attached file, from its kept
     * original, in a new temporary folder under the file's own name.
     *
     * @param int $attachment_id Attachment ID.
     * @return string|WP_Error Path of the copy.
     */
    private static function crop_source($attachment_id) {
        $record   = self::record($attachment_id);
        $restored = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::ensure_local($attachment_id) : true;
        if (is_wp_error($restored)) {
            return $restored;
        }
        $original = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::ensure_original_local($record) : true;
        if (is_wp_error($original)) {
            return $original;
        }
        $backup = self::backup_path($record);
        if (!$backup || !is_file($backup)) {
            return new WP_Error('watermark_no_original', __('No unmarked original was kept for this picture.', 'seoprostack'));
        }
        if (!self::record_current($attachment_id, $record)) {
            return new WP_Error('watermark_changed', __('This picture was edited or replaced after it was marked, so the kept original is out of date.', 'seoprostack'));
        }
        $file = (string) get_attached_file($attachment_id);
        $dir  = trailingslashit(get_temp_dir()) . 'seoprostack-crop-' . strtolower(wp_generate_password(12, false));
        if (!wp_mkdir_p($dir)) {
            return new WP_Error('watermark_crop', __('A clean copy for cropping could not be made.', 'seoprostack'));
        }
        $copy = $dir . '/' . wp_basename($file);
        if (self::write_crop_copy($file, $backup, $copy)) {
            if (class_exists('SEOProStack_Media_Storage')) {
                SEOProStack_Media_Storage::finish_original($record);
            }
            return $copy;
        }
        self::crop_cleanup($dir);
        return new WP_Error('watermark_crop', __('A clean copy for cropping could not be made.', 'seoprostack'));
    }

    /**
     * Copy or resize the kept original to match the attached file's dimensions.
     *
     * @param string $file   Attached file path.
     * @param string $backup Kept original path.
     * @param string $copy   Destination path in temp dir.
     * @return bool
     */
    private static function write_crop_copy($file, $backup, $copy) {
        $size   = wp_getimagesize($file);
        $editor = $size ? wp_get_image_editor($backup) : null;
        if (!$editor || is_wp_error($editor)) {
            return false;
        }
        // The kept original may be the one WordPress kept before scaling
        // or rotating the attached file: make it the attached file's size.
        $rotated = $editor->maybe_exif_rotate();
        $now     = $editor->get_size();
        $same    = (int) $now['width'] === (int) $size[0] && (int) $now['height'] === (int) $size[1];
        if ($same && true !== $rotated) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled.
            $done = @copy($backup, $copy);
        } else {
            $resized = $same ? true : $editor->resize((int) $size[0], (int) $size[1], true);
            $done    = !is_wp_error($resized) && !is_wp_error($editor->save($copy));
        }
        return $done && is_file($copy);
    }

    /**
     * While WordPress crops: the chosen picture's file is the clean copy.
     *
     * @param string $file          Attached file.
     * @param int    $attachment_id Attachment ID.
     * @return string
     */
    public static function crop_attached_file($file, $attachment_id) {
        return self::$crop_id && (int) $attachment_id === self::$crop_id ? self::$crop_path : $file;
    }

    /**
     * The cropped file was saved beside the clean copy: move it beside the
     * chosen picture, where WordPress would have saved it, and stop
     * pointing at the copy.
     *
     * @param string $cropped       Cropped file.
     * @param int    $attachment_id Chosen picture's ID.
     * @return string
     */
    public static function crop_file_in_uploads($cropped, $attachment_id) {
        if (!self::$crop_id || (int) $attachment_id !== self::$crop_id) {
            return $cropped;
        }
        $copy            = self::$crop_path;
        self::$crop_id   = 0;
        self::$crop_path = '';
        remove_filter('get_attached_file', array(__CLASS__, 'crop_attached_file'), 99);
        $file = get_attached_file($attachment_id);
        if (!$file || !is_string($cropped) || dirname($cropped) !== dirname($copy) || !is_file($cropped)) {
            return $cropped;
        }
        $dir    = dirname($file);
        $target = $dir . '/' . wp_unique_filename($dir, wp_basename($cropped));
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled.
        if (!@copy($cropped, $target)) {
            return $cropped;
        }
        self::crop_cleanup(dirname($copy));
        return $target;
    }

    /**
     * Delete a temporary crop folder and its files.
     *
     * @param string $dir Folder made by crop_source().
     */
    public static function crop_cleanup($dir) {
        if (0 !== strpos(wp_basename($dir), 'seoprostack-crop-') || !is_dir($dir)) {
            return;
        }
        $paths = glob($dir . '/*');
        foreach (is_array($paths) ? $paths : array() as $path) {
            if (is_file($path)) {
                wp_delete_file($path);
            }
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty temporary folder.
        @rmdir($dir);
    }

    /**
     * Restore only the assigned attachment, preserving it on any failure.
     *
     * @param int $attachment_id Site image attachment ID.
     */
    private static function restore_site_image($attachment_id) {
        if ($attachment_id <= 0 || self::$lock || !self::record($attachment_id)) {
            return;
        }
        $result = self::remove($attachment_id);
        if (is_wp_error($result)) {
            self::site_image_failed($attachment_id, $result);
        }
    }

    /**
     * Log a site picture that keeps its watermark, and tell admins once.
     *
     * @param int      $attachment_id Attachment ID.
     * @param WP_Error $error         Why.
     */
    private static function site_image_failed($attachment_id, WP_Error $error) {
        /* translators: 1: attachment ID, 2: reason the watermark could not be removed */
        $message = sprintf(__('SEO Pro Stack could not remove the watermark from site picture #%1$d: %2$s Upload an unmarked picture to replace it.', 'seoprostack'), $attachment_id, $error->get_error_message());
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a failed automatic restoration must be visible in the server log.
        error_log('SEO Pro Stack watermark [' . $error->get_error_code() . '] attachment ' . $attachment_id . ': ' . $error->get_error_message());
        set_transient('seoprostack_watermark_error_site_image', $message, DAY_IN_SECONDS);
    }

    /**
     * Show automatic restoration failures once, including WP-CLI assignments.
     */
    public static function site_image_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $key     = 'seoprostack_watermark_error_site_image';
        $message = get_transient($key);
        if ($message) {
            delete_transient($key);
            printf('<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html((string) $message));
        }
    }

    /**
     * Row and bulk actions on Media → Library.
     */
    public static function library_hooks() {
        add_filter('media_row_actions', array(__CLASS__, 'row_action'), 10, 2);
        add_filter('bulk_actions-upload', array(__CLASS__, 'bulk_action'));
        add_filter('handle_bulk_actions-upload', array(__CLASS__, 'handle_bulk'), 10, 3);
        add_action('admin_notices', array(__CLASS__, 'notice'));
        add_filter('removable_query_args', array(__CLASS__, 'removable_query_args'));
    }

    /* --------------------------------------------------------------------- */
    /* The watermark                                                          */
    /* --------------------------------------------------------------------- */

    /**
     * The watermark picture: its attachment ID, size and files.
     *
     * @param bool $restore Restore removed files (false for read-only CLI runs).
     * @return array|WP_Error id, width, height, files => [[path, width, height]].
     */
    public static function mark($restore = true) {
        $id = self::resolve_mark_id();
        if (is_wp_error($id)) {
            return $id;
        }
        // The mark is read from its files, which Media in cloud storage may have removed.
        $restored = $restore && class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::ensure_local($id) : true;
        if (is_wp_error($restored)) {
            return $restored;
        }

        $file = get_attached_file($id);
        if (!$file || !is_file($file)) {
            return new WP_Error('watermark_missing', __('The watermark picture’s file is missing.', 'seoprostack'));
        }
        $mime = get_post_mime_type($id);
        if ('image/svg+xml' === $mime) {
            return new WP_Error('watermark_svg', __('The watermark is an SVG file, which cannot be added to pictures. Use a PNG.', 'seoprostack'));
        }
        if (!in_array($mime, self::TYPES, true)) {
            return new WP_Error('watermark_type', __('The watermark must be a PNG, JPEG, GIF, WebP or AVIF picture.', 'seoprostack'));
        }

        return self::mark_descriptor($id, $file);
    }

    /**
     * Resolve the configured watermark attachment ID.
     *
     * @return int|WP_Error
     */
    private static function resolve_mark_id() {
        $which = (string) SEOProStack_Settings::get('watermark_images_mark');
        if ('logo' === $which) {
            $id   = (int) get_theme_mod('custom_logo');
            $id   = $id ? $id : (int) get_option('site_logo');
            $none = __('This site has no logo. Add one in the theme settings, or choose another watermark.', 'seoprostack');
        } elseif ('image' === $which) {
            $id   = (int) SEOProStack_Settings::get('watermark_images_image');
            $none = __('Choose a picture for the watermark.', 'seoprostack');
        } else {
            $id   = (int) get_option('site_icon');
            $none = __('This site has no site icon. Add one, or choose another watermark.', 'seoprostack');
        }
        return $id > 0 ? $id : new WP_Error('watermark_none', $none);
    }

    /**
     * Collect dimensions and available size files for the watermark attachment.
     *
     * @param int    $id   Attachment ID.
     * @param string $file Attached file path.
     * @return array|WP_Error
     */
    private static function mark_descriptor($id, $file) {
        $meta = wp_get_attachment_metadata($id);
        $meta = is_array($meta) ? $meta : array();
        if (empty($meta['width']) || empty($meta['height'])) {
            $size = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled.
            if (!$size) {
                return new WP_Error('watermark_mark', __('The watermark picture could not be read.', 'seoprostack'));
            }
            $meta['width']  = (int) $size[0];
            $meta['height'] = (int) $size[1];
        }
        $files = array(array('path' => $file, 'width' => (int) $meta['width'], 'height' => (int) $meta['height']));
        foreach (isset($meta['sizes']) && is_array($meta['sizes']) ? $meta['sizes'] : array() as $size) {
            if (empty($size['file']) || empty($size['width']) || empty($size['height'])) {
                continue;
            }
            $path = dirname($file) . '/' . wp_basename($size['file']);
            if (is_file($path)) {
                $files[] = array('path' => $path, 'width' => (int) $size['width'], 'height' => (int) $size['height']);
            }
        }
        return array('id' => $id, 'width' => (int) $meta['width'], 'height' => (int) $meta['height'], 'files' => $files);
    }

    /**
     * Fingerprint the actual mark files and every setting affecting output.
     * Never restore files or persist a cache while calculating it.
     *
     * @param array $mark mark().
     * @return string|WP_Error
     */
    private static function mark_signature(array $mark) {
        $parts = array('id' => $mark['id']);
        foreach ($mark['files'] as $file) {
            $digest = hash_file('sha256', $file['path']);
            if (false === $digest) {
                return new WP_Error('watermark_signature', __('The watermark picture could not be read.', 'seoprostack'));
            }
            $parts[] = array($file['width'], $file['height'], $digest);
        }
        foreach (array('mark', 'image', 'position', 'size', 'margin', 'opacity', 'min') as $key) {
            $parts[$key] = SEOProStack_Settings::get('watermark_images_' . $key);
        }
        return hash('sha256', (string) wp_json_encode($parts));
    }

    /**
     * The smallest file of the watermark at least as large as needed, so
     * it is scaled down, not up.
     *
     * @param array $mark   mark().
     * @param int   $width  Width needed.
     * @param int   $height Height needed.
     * @return string
     */
    private static function mark_file(array $mark, $width, $height) {
        $best = null;
        foreach ($mark['files'] as $file) {
            if ($file['width'] >= $width && $file['height'] >= $height && (null === $best || $file['width'] < $best['width'])) {
                $best = $file;
            }
        }
        return null === $best ? $mark['files'][0]['path'] : $best['path'];
    }

    /**
     * Where the watermark goes on a picture.
     *
     * @param array $mark   mark().
     * @param int   $width  Picture width.
     * @param int   $height Picture height.
     * @return array|false x, y, width, height; false when it would be too small.
     */
    public static function placement(array $mark, $width, $height) {
        $share  = max(1, (int) SEOProStack_Settings::get('watermark_images_size')) / 100;
        $scale  = min($width * $share / max(1, $mark['width']), $height * $share / max(1, $mark['height']));
        $mark_w = (int) round($mark['width'] * $scale);
        $mark_h = (int) round($mark['height'] * $scale);
        if ($mark_w < 8 || $mark_h < 8) {
            return false;
        }
        $margin   = (int) round(min($width, $height) * max(0, (int) SEOProStack_Settings::get('watermark_images_margin')) / 100);
        $position = (string) SEOProStack_Settings::get('watermark_images_position');

        $x = (int) round(($width - $mark_w) / 2);
        if (false !== strpos($position, 'left')) {
            $x = $margin;
        } elseif (false !== strpos($position, 'right')) {
            $x = $width - $mark_w - $margin;
        }
        $y = (int) round(($height - $mark_h) / 2);
        if (false !== strpos($position, 'top')) {
            $y = $margin;
        } elseif (false !== strpos($position, 'bottom')) {
            $y = $height - $mark_h - $margin;
        }
        return array(
            'x'      => max(0, $x),
            'y'      => max(0, $y),
            'width'  => $mark_w,
            'height' => $mark_h,
        );
    }

    /**
     * An editor that can mark a file, following WordPress's choice of image
     * library (Imagick, then GD, unless changed with wp_image_editors).
     *
     * @param string $path File path.
     * @param string $mime MIME type.
     * @return SEOProStack_Watermark_GD|SEOProStack_Watermark_Imagick|WP_Error
     */
    private static function editor($path, $mime) {
        $classes = self::editor_classes();
        foreach ($classes as $class) {
            $args = array('path' => $path, 'mime_type' => $mime);
            if (!call_user_func(array($class, 'test'), $args) || !call_user_func(array($class, 'supports_mime_type'), $mime)) {
                continue;
            }
            $editor = new $class($path);
            $loaded = $editor->load();
            return is_wp_error($loaded) ? $loaded : $editor;
        }
        return new WP_Error('watermark_editor', __('This server’s image library cannot change this type of picture.', 'seoprostack'));
    }

    /**
     * Watermark editor classes in WordPress's order of preference.
     *
     * @return list<class-string<SEOProStack_Watermark_GD|SEOProStack_Watermark_Imagick>>
     */
    private static function editor_classes() {
        require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
        require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
        require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
        require_once SEOPROSTACK_DIR . 'includes/image-editors/class-seoprostack-watermark-gd.php';
        require_once SEOPROSTACK_DIR . 'includes/image-editors/class-seoprostack-watermark-imagick.php';

        $ours    = array(
            'WP_Image_Editor_Imagick' => 'SEOProStack_Watermark_Imagick',
            'WP_Image_Editor_GD'      => 'SEOProStack_Watermark_GD',
        );
        $classes = array();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, read to follow WordPress's choice.
        foreach ((array) apply_filters('wp_image_editors', array('WP_Image_Editor_Imagick', 'WP_Image_Editor_GD')) as $class) {
            if (is_string($class) && isset($ours[$class])) {
                $classes[] = $ours[$class];
            }
        }
        return $classes;
    }

    /**
     * Whether this server can mark pictures at all.
     *
     * @return bool
     */
    public static function can_mark() {
        foreach (self::editor_classes() as $class) {
            if (call_user_func(array($class, 'test'), array())) {
                return true;
            }
        }
        return false;
    }

    /* --------------------------------------------------------------------- */
    /* Marking                                                                */
    /* --------------------------------------------------------------------- */

    /**
     * WordPress 7.1 lets the browser process uploads: the original arrives
     * with generate_sub_sizes=false, then the browser's sizes, then a
     * finalize request. Mark at finalize, when every size exists.
     *
     * @param mixed           $response Response so far.
     * @param array           $handler  Route handler.
     * @param WP_REST_Request $request  Request.
     * @return mixed
     */
    public static function note_client_processing($response, $handler, $request) {
        if ($request instanceof WP_REST_Request && 0 === strpos($request->get_route(), '/wp/v2/media')) {
            $route = $request->get_route();
            if (preg_match('#^/wp/v2/media/\d+/sideload#', $route)
                || ('/wp/v2/media' === $route && 'POST' === $request->get_method() && false === $request->get_param('generate_sub_sizes'))
            ) {
                self::$client_processed = true;
            }
            if (preg_match('#^/wp/v2/media/\d+/finalize#', $route)) {
                self::$finalizing = true;
            }
        }
        return $response;
    }

    /**
     * A new upload that may be marked: claim it as soon as it is inserted,
     * before WordPress makes its sizes. WordPress saves the picture's details
     * after each size it makes, so a storage or WebP and AVIF batch in
     * another request could otherwise take the picture before
     * after_generate() claims it, and copy files while they are marked
     * (#1220). The claim ends when after_generate() is done with it, when
     * this request inserts another upload (one at a time: that one's sizes
     * are made), or when this request ends; one left by a PHP that stopped
     * expires (CLAIM_TTL).
     *
     * @param int $attachment_id Attachment ID.
     */
    public static function claim_upload($attachment_id) {
        $id = (int) $attachment_id;
        if (!$id || self::$lock || self::$client_processed || isset(self::$claims[$id])
            || !SEOProStack_Settings::get('watermark_images_new')
            || !in_array(get_post_mime_type($id), self::TYPES, true)) {
            return;
        }
        self::unclaim_uploads();
        self::$upload_claims[$id] = self::claim($id);
        if (!has_action('shutdown', array(__CLASS__, 'unclaim_uploads'))) {
            add_action('shutdown', array(__CLASS__, 'unclaim_uploads'));
        }
    }

    /**
     * End this request's claims on new uploads (claim_upload()).
     */
    public static function unclaim_uploads() {
        foreach (self::$upload_claims as $id => $token) {
            self::unclaim($id, $token);
        }
        self::$upload_claims = array();
    }

    /**
     * End this request's claim on one new upload, if it has one.
     *
     * @param int $id Attachment ID.
     */
    private static function unclaim_upload($id) {
        if (isset(self::$upload_claims[$id])) {
            self::unclaim($id, self::$upload_claims[$id]);
            unset(self::$upload_claims[$id]);
        }
    }

    /**
     * After WordPress has made every size of a picture: mark new uploads.
     * Sizes made again later from a marked picture carry the watermark
     * already, so they are only noted. A new upload's claim from its
     * insertion (claim_upload()) ends here, marked or not.
     *
     * @param array  $metadata      Metadata.
     * @param int    $attachment_id Attachment ID.
     * @param string $context       create or update.
     * @return array
     */
    public static function after_generate($metadata, $attachment_id, $context = 'create') {
        try {
            return self::generated($metadata, (int) $attachment_id, $context);
        } finally {
            self::unclaim_upload((int) $attachment_id);
        }
    }

    /**
     * after_generate(), within the new upload's claim, if it has one.
     *
     * @param array  $metadata      Metadata.
     * @param int    $attachment_id Attachment ID.
     * @param string $context       create or update.
     * @return array
     */
    private static function generated($metadata, $attachment_id, $context) {
        if (self::$lock || self::$client_processed || !is_array($metadata)) {
            return $metadata;
        }
        $lease = SEOProStack_Media_Storage::lease();
        if (!$lease) {
            if (!self::enabled() || !SEOProStack_Settings::get('watermark_images_new') || self::record($attachment_id)) {
                return $metadata;
            }
            if ('create' !== $context) {
                // A finalizing browser upload may touch files a media batch
                // owns, so preserve the queued path for update contexts.
                if (!self::$finalizing) {
                    return $metadata;
                }
                update_post_meta((int) $attachment_id, self::QUEUED_META, time());
                if (self::queue('add', array((int) $attachment_id))) {
                    return $metadata;
                }
                if ((int) $attachment_id > 0) {
                    delete_post_meta((int) $attachment_id, self::QUEUED_META);
                }
                return self::after_generate_locked($metadata, $attachment_id, $context, true);
            }
            // A new upload cannot be claimed by another batch, so mark it in
            // this request while the claim keeps storage from publishing
            // clean files mid-mark. Claimed before changing files: the running
            // storage batch may otherwise reach this new upload while it is
            // being marked. A claim holds with no batch running, which the
            // queued barrier does not (mark_queued()).
            $token = self::claim((int) $attachment_id);
            try {
                // This claim is the request's own now (claimed_elsewhere()
                // leaves out only the latest), so the one from insertion goes.
                self::unclaim_upload((int) $attachment_id);
                return self::after_generate_locked($metadata, $attachment_id, $context, true);
            } finally {
                // Inline marking has finished (or failed), so storage may go on.
                self::unclaim((int) $attachment_id, $token);
            }
        }
        try {
            wp_cache_delete($attachment_id, 'post_meta');
            return self::after_generate_locked($metadata, $attachment_id, $context);
        } finally {
            SEOProStack_Media_Storage::release($lease);
        }
    }

    /**
     * Check and update generation ownership under the shared media lease.
     *
     * @param array $metadata Metadata.
     * @param int $attachment_id ID.
     * @param string $context Generation context.
     * @param bool $unleased Mark without the lease (a new upload no batch can take).
     * @return array
     */
    private static function after_generate_locked($metadata, $attachment_id, $context, $unleased = false) {
        $record = self::record($attachment_id);
        if (!empty($record['remark_pending'])) {
            // An interrupted refresh owns intermediate files, not a replacement.
            // Preserve its original until an explicit refresh/removal finishes.
            return $metadata;
        }
        if ($record && !self::record_current($attachment_id, $record)) {
            // A new file (replaced): the kept original is of the old one.
            self::forget($attachment_id);
            $record = array();
        }
        if ($record && !self::$finalizing) {
            $file = get_attached_file($attachment_id);
            if (!$file) {
                return $metadata;
            }
            foreach (self::file_names($file, $metadata) as $name) {
                if (!isset($record['files'][$name]) && is_file(dirname($file) . '/' . $name)) {
                    $record['files'][$name] = (int) filesize(dirname($file) . '/' . $name);
                }
            }
            update_post_meta($attachment_id, self::META, $record);
            return $metadata;
        }
        if (!$record && (!SEOProStack_Settings::get('watermark_images_new') || ('create' !== $context && !self::$finalizing))) {
            return $metadata;
        }
        $result = $unleased ? self::mark_locked($attachment_id, $metadata) : self::mark_attachment($attachment_id, $metadata);
        return is_array($result) ? $result : $metadata;
    }

    /**
     * Why an attachment cannot be marked, if it cannot.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $read_file     Also read the file to find animations
     *                            (skipped for Media Library rows).
     * @return WP_Error|null
     */
    public static function unmarkable($attachment_id, $read_file = true) {
        $attachment_id = (int) $attachment_id;
        // First, so a picture never to be marked is not brought back from
        // cloud storage only to be left alone.
        if (self::skipped($attachment_id)) {
            return new WP_Error('watermark_never', __('Its details say “Never watermark”.', 'seoprostack'));
        }
        if (self::products_left() && self::product_picture($attachment_id)) {
            return new WP_Error('watermark_product', __('It is a product picture, and “Leave product pictures unmarked” is on.', 'seoprostack'));
        }
        $stored = self::ensure_local_for_check($attachment_id, $read_file);
        if (is_wp_error($stored)) {
            return $stored;
        }
        $reason = self::unmarkable_file_reason($attachment_id, $stored, $read_file);
        if ($reason) {
            return $reason;
        }
        /**
         * Whether a picture may be marked.
         *
         * @param bool $mark          Return false to leave it alone.
         * @param int  $attachment_id Attachment ID.
         */
        if (!apply_filters('seoprostack_watermark_attachment', true, $attachment_id)) {
            return new WP_Error('watermark_filtered', __('Left alone by a filter.', 'seoprostack'));
        }
        return null;
    }

    /**
     * Restore a cloud-offloaded attachment locally when file inspection is needed.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $read_file     Whether local file access is required.
     * @return bool|WP_Error True if the file remains offloaded, false if local.
     */
    private static function ensure_local_for_check($attachment_id, $read_file) {
        // Media in cloud storage may have removed the local files: bring
        // them back to mark them; a Media Library row only lists them.
        $stored = class_exists('SEOProStack_Media_Storage') && SEOProStack_Media_Storage::removed($attachment_id);
        if ($stored && $read_file) {
            $restored = SEOProStack_Media_Storage::ensure_local($attachment_id);
            if (is_wp_error($restored)) {
                return $restored;
            }
            return false;
        }
        return $stored;
    }

    /**
     * Check file, MIME type, site-image, Easy Watermark and animation rules.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $stored        Whether the file is currently offloaded.
     * @param bool $read_file     Whether to inspect file contents for animation.
     * @return WP_Error|null
     */
    private static function unmarkable_file_reason($attachment_id, $stored, $read_file) {
        $file = get_attached_file($attachment_id);
        $mime = get_post_mime_type($attachment_id);
        if (!$file || (!$stored && !is_file($file)) || !in_array($mime, self::TYPES, true)) {
            return new WP_Error('watermark_not_image', __('Not a picture that can be marked.', 'seoprostack'));
        }
        if (false !== stripos(wp_basename($file), 'nowatermark')) {
            return new WP_Error('watermark_excluded', __('The file name says “nowatermark”.', 'seoprostack'));
        }
        // Site icons, logos, headers and backgrounds cropped in the Customizer.
        if ('' !== (string) get_post_meta($attachment_id, '_wp_attachment_context', true)) {
            return new WP_Error('watermark_site_image', __('Site icons, logos and headers are not marked.', 'seoprostack'));
        }
        if (in_array($attachment_id, array((int) get_option('site_icon'), (int) get_theme_mod('custom_logo'), (int) get_theme_mod('mobile_logo'), (int) get_option('site_logo'), (int) SEOProStack_Settings::get('watermark_images_image'), (int) SEOProStack_Settings::get('rank_math_social_image')), true)) {
            return new WP_Error('watermark_is_mark', __('This picture is the watermark, site icon or default social image.', 'seoprostack'));
        }
        if (get_post_meta($attachment_id, '_ew_applied_watermarks', true)) {
            return new WP_Error('watermark_easy_watermark', __('Easy Watermark has already marked this picture.', 'seoprostack'));
        }
        if ($read_file && self::is_animated($file, $mime)) {
            return new WP_Error('watermark_animated', __('Animated pictures are not marked.', 'seoprostack'));
        }
        return null;
    }

    /**
     * Mark the files of an attachment that are not marked yet: the file,
     * the original WordPress kept, then every size large enough. The first
     * time, keep an unmarked copy of the original (if chosen).
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $metadata      Metadata (sizes to mark).
     * @return array|string|WP_Error Metadata with new file sizes when marked;
     *                               "small" when nothing was large enough.
     */
    public static function mark_attachment($attachment_id, array $metadata) {
        $lease = SEOProStack_Media_Storage::lease_wait();
        if (!$lease) {
            return new WP_Error('watermark_busy', __('A media batch is running; retry watermarking later.', 'seoprostack'));
        }
        try {
            return self::mark_locked($attachment_id, $metadata);
        } finally {
            SEOProStack_Media_Storage::release($lease);
        }
    }

    /**
     * Mark files under the shared storage/watermark lease, or under this
     * request's claim on the picture (claim()).
     *
     * @param int $attachment_id ID.
     * @param array $metadata Metadata.
     * @return array|string|WP_Error
     */
    private static function mark_locked($attachment_id, array $metadata) {
        $attachment_id = (int) $attachment_id;
        $precheck      = self::mark_locked_precheck($attachment_id);
        if (is_wp_error($precheck)) {
            return $precheck;
        }
        list($mark, $signature) = $precheck;
        wp_raise_memory_limit('image');

        $file    = (string) get_attached_file($attachment_id); // unmarkable() checked that it is a file.
        $dir     = dirname($file);
        $record  = self::record($attachment_id);
        $first   = !$record;
        $refresh = !empty($record['remark_pending']);
        if ($refresh) {
            $record['files'] = array();
        }
        if ($first) {
            $record = self::init_mark_record($file, $dir, $metadata);
            if (is_wp_error($record)) {
                return $record;
            }
        }

        list($errors, $marked) = self::mark_attachment_files($file, $dir, $metadata, $mark, $record);
        if (!isset($record['files'][wp_basename($file)])) {
            return self::handle_unmarked_main($attachment_id, $record, $first, $refresh, $errors);
        }
        self::save_mark_record($attachment_id, $file, $record, $signature, $first, $refresh, $errors);
        if ($marked) {
            $metadata = self::sync_marked_filesizes($file, $record, $metadata);
        }
        do_action('seoprostack_media_files_changed', $attachment_id);
        return $errors ? $errors[0] : $metadata;
    }

    /**
     * Validate claim, markability, watermark image and signature before marking.
     *
     * @param int $attachment_id Attachment ID.
     * @return array{0:array,1:string}|WP_Error
     */
    private static function mark_locked_precheck($attachment_id) {
        $busy = self::claimed_elsewhere($attachment_id);
        if ($busy) {
            return $busy;
        }
        $why_not = self::unmarkable($attachment_id);
        if ($why_not) {
            return $why_not;
        }
        $mark = self::mark();
        if (is_wp_error($mark)) {
            return $mark;
        }
        $signature = self::mark_signature($mark);
        return is_wp_error($signature) ? $signature : array($mark, $signature);
    }

    /**
     * Initialize a new watermark record and back up the original if configured.
     *
     * @param string $file     Attached file path.
     * @param string $dir      Directory path.
     * @param array  $metadata Attachment metadata.
     * @return array|WP_Error
     */
    private static function init_mark_record($file, $dir, array $metadata) {
        $source = !empty($metadata['original_image']) && is_file($dir . '/' . wp_basename($metadata['original_image']))
            ? wp_basename($metadata['original_image'])
            : wp_basename($file);
        $record = array('files' => array(), 'source' => $source, 'backup' => '');
        if (SEOProStack_Settings::get('watermark_images_keep')) {
            $backup = self::keep_original($dir . '/' . $source);
            if (is_wp_error($backup)) {
                return $backup;
            }
            $record['backup'] = $backup;
        }
        return $record;
    }

    /**
     * Stamp each unmarked size file of an attachment.
     *
     * @param string $file     Attached file path.
     * @param string $dir      Directory path.
     * @param array  $metadata Attachment metadata.
     * @param array  $mark     mark().
     * @param array  $record   Watermark record (by reference).
     * @return array{0:WP_Error[],1:int}
     */
    private static function mark_attachment_files($file, $dir, array $metadata, array $mark, array &$record) {
        $errors = array();
        $marked = 0;
        foreach (self::file_names($file, $metadata) as $name) {
            if (isset($record['files'][$name]) || !is_file($dir . '/' . $name)) {
                continue;
            }
            $bytes = self::mark_file_at($dir . '/' . $name, $mark);
            $main  = wp_basename($file) === $name;
            if (is_wp_error($bytes)) {
                $errors[] = $bytes;
            } elseif ($bytes > 0) {
                $record['files'][$name] = $bytes;
                $marked++;
                continue;
            }
            if ($main) {
                // The main file comes first and is the largest: when it is
                // not marked, nothing else is changed.
                break;
            }
        }
        return array($errors, $marked);
    }

    /**
     * Clean up or preserve recovery state when the main file was not marked.
     *
     * @param int        $attachment_id Attachment ID.
     * @param array      $record        Watermark record.
     * @param bool       $first         Whether this is the first mark.
     * @param bool       $refresh       Whether this is a refresh run.
     * @param WP_Error[] $errors        Marking errors.
     * @return string|WP_Error
     */
    private static function handle_unmarked_main($attachment_id, array $record, $first, $refresh, array $errors) {
        // The main file is not marked (too small or failed): nothing is.
        if ($first) {
            self::delete_backup($record);
        } elseif ($refresh && !$errors) {
            // Retain ownership and the upload barrier when new settings
            // cannot mark the restored picture. Never publish clean sizes
            // or delete the only kept original merely because it is small.
            $record['remark_pending'] = true;
            update_post_meta($attachment_id, self::META, $record);
            return new WP_Error('watermark_small', 'The restored picture is too small for this mark.');
        }
        return $errors ? $errors[0] : 'small';
    }

    /**
     * Persist updated watermark metadata after marking.
     *
     * @param int        $attachment_id Attachment ID.
     * @param string     $file          Attached file path.
     * @param array      $record        Watermark record.
     * @param string     $signature     Mark signature.
     * @param bool       $first         Whether this is the first mark.
     * @param bool       $refresh       Whether this is a refresh run.
     * @param WP_Error[] $errors        Marking errors.
     */
    private static function save_mark_record($attachment_id, $file, array $record, $signature, $first, $refresh, array $errors) {
        unset($record['remark_pending'], $record['refresh_paths']);
        if ($errors) {
            unset($record['signature']);
            if ($refresh) {
                $record['remark_pending'] = true;
                $record['refresh_paths']  = array(_wp_relative_upload_path($file));
            }
        } elseif ($first || $refresh) {
            // Merely observing already-marked files must not make an old mark
            // appear current (for example during browser finalization).
            $record['signature'] = $signature;
            $record['marked_at'] = time();
        }
        update_post_meta($attachment_id, self::META, $record);
    }

    /**
     * Update filesize entries in attachment metadata after marking.
     *
     * @param string $file     Attached file path.
     * @param array  $record   Watermark record.
     * @param array  $metadata Attachment metadata.
     * @return array
     */
    private static function sync_marked_filesizes($file, array $record, array $metadata) {
        clearstatcache();
        if (isset($record['files'][wp_basename($file)])) {
            $metadata['filesize'] = $record['files'][wp_basename($file)];
        }
        foreach (isset($metadata['sizes']) && is_array($metadata['sizes']) ? $metadata['sizes'] : array() as $size => $data) {
            if (!empty($data['file']) && isset($record['files'][wp_basename($data['file'])])) {
                $metadata['sizes'][$size]['filesize'] = $record['files'][wp_basename($data['file'])];
            }
        }
        return $metadata;
    }

    /**
     * Mark one file in place.
     *
     * @param string $path File path.
     * @param array  $mark mark().
     * @return int|WP_Error Bytes of the marked file; 0 when too small.
     */
    private static function mark_file_at($path, array $mark) {
        $type = wp_check_filetype($path);
        $mime = $type['type'];
        if (!in_array($mime, self::TYPES, true) || self::is_animated($path, $mime)) {
            return 0;
        }
        $size = @getimagesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled.
        $min  = max(0, (int) SEOProStack_Settings::get('watermark_images_min'));
        if (!$size || min((int) $size[0], (int) $size[1]) < $min) {
            return 0;
        }

        $editor = self::editor($path, $mime);
        if (is_wp_error($editor)) {
            return $editor;
        }
        // The saved file has no orientation tag, so turn the picture upright.
        $editor->maybe_exif_rotate();
        $dims  = $editor->get_size();
        $place = self::placement($mark, (int) $dims['width'], (int) $dims['height']);
        if (!$place) {
            return 0;
        }
        $stamped = $editor->stamp(self::mark_file($mark, $place['width'], $place['height']), $place['width'], $place['height'], $place['x'], $place['y'], (int) SEOProStack_Settings::get('watermark_images_opacity') / 100);
        if (is_wp_error($stamped)) {
            return $stamped;
        }
        return self::save_marked_file($editor, $path, $mime);
    }

    /**
     * Save a stamped editor image atomically over the target file path.
     *
     * @param WP_Image_Editor $editor Image editor.
     * @param string          $path   Target file path.
     * @param string          $mime   Expected MIME type.
     * @return int|WP_Error Bytes of the saved file.
     */
    private static function save_marked_file($editor, $path, $mime) {
        // Unique, so a bulk action and a background batch do not write over
        // each other's file.
        $temp = $path . '.sps-tmp' . wp_generate_password(6, false) . '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION)); // WordPress lowercases the saved extension.
        try {
            $saved = $editor->save($temp, $mime);
        } catch (\Throwable $error) {
            $saved = new WP_Error('watermark_save', __('The marked picture could not be saved.', 'seoprostack'));
        }
        if (is_wp_error($saved)) {
            // A failed save can leave an empty file behind.
            if (is_file($temp)) {
                wp_delete_file($temp);
            }
            return $saved;
        }
        clearstatcache();
        // Another plugin may change the output format or name.
        if (empty($saved['path']) || $saved['path'] !== $temp || $saved['mime-type'] !== $mime || !is_file($temp)) {
            if (!empty($saved['path']) && is_file($saved['path'])) {
                wp_delete_file($saved['path']);
            }
            if (is_file($temp)) {
                wp_delete_file($temp);
            }
            return new WP_Error('watermark_save', __('The marked picture could not be saved.', 'seoprostack'));
        }
        if (!@rename($temp, $path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- same directory.
            wp_delete_file($temp);
            return new WP_Error('watermark_save', __('The marked picture could not be saved.', 'seoprostack'));
        }
        self::delete_copies($path);
        clearstatcache();
        return (int) filesize($path);
    }

    /**
     * Mark an existing picture. A marked picture with a kept original is
     * marked again from the original, with the current settings.
     *
     * @param int $attachment_id Attachment ID.
     * @return string|WP_Error added, small or marked (marked, nothing kept).
     */
    public static function add($attachment_id) {
        $lease = SEOProStack_Media_Storage::lease_wait();
        if (!$lease) {
            return new WP_Error('watermark_busy', __('A media batch is running; retry watermarking later.', 'seoprostack'));
        }
        try {
            return self::add_locked($attachment_id);
        } finally {
            SEOProStack_Media_Storage::release($lease);
        }
    }

    /**
     * Re-mark implementation under the shared lease.
     *
     * @param int $attachment_id ID.
     * @return string|WP_Error
     */
    private static function add_locked($attachment_id) {
        $attachment_id = (int) $attachment_id;
        // Before a marked picture's mark comes off to be made again: "Never
        // watermark" leaves the picture as it is (Remove watermark unmarks).
        if (self::skipped($attachment_id)) {
            return new WP_Error('watermark_never', __('Its details say “Never watermark”.', 'seoprostack'));
        }
        $record        = self::record($attachment_id);
        if ($record) {
            if (empty($record['backup'])) {
                return 'marked';
            }
            // Protected pictures are checked before their mark comes off, so a
            // skipped re-mark never starts a refresh.
            $why_not = self::unmarkable($attachment_id, false);
            if ($why_not) {
                return $why_not;
            }
            $removed = self::remove($attachment_id, true);
            if (is_wp_error($removed)) {
                return $removed;
            }
        }
        $meta = wp_get_attachment_metadata($attachment_id);
        if (!is_array($meta)) {
            return new WP_Error('watermark_not_image', __('Not a picture that can be marked.', 'seoprostack'));
        }
        $result = self::mark_attachment($attachment_id, $meta);
        if (is_array($result)) {
            wp_update_attachment_metadata($attachment_id, $result);
            delete_transient('dirsize_cache');
            return 'added';
        }
        return $result;
    }

    /**
     * Mark a picture that has no mark yet without the media lease, so
     * uploads, removals and other runners go on meanwhile. The caller holds
     * this request's claim on it (claim()), which Media in cloud storage,
     * WebP and AVIF images and other markers respect, and brought its
     * removed files back under the lease. A picture marked meanwhile is
     * marked again from its original under the lease, as add() does.
     *
     * @param int $attachment_id Attachment ID.
     * @return string|WP_Error added, small or marked.
     */
    private static function add_unleased($attachment_id) {
        $attachment_id = (int) $attachment_id;
        wp_cache_delete($attachment_id, 'post_meta');
        if (self::record($attachment_id)) {
            return self::add($attachment_id);
        }
        if (self::skipped($attachment_id)) {
            return new WP_Error('watermark_never', __('Its details say “Never watermark”.', 'seoprostack'));
        }
        $meta = wp_get_attachment_metadata($attachment_id);
        if (!is_array($meta)) {
            return new WP_Error('watermark_not_image', __('Not a picture that can be marked.', 'seoprostack'));
        }
        $result = self::mark_locked($attachment_id, $meta);
        if (is_array($result)) {
            wp_update_attachment_metadata($attachment_id, $result);
            delete_transient('dirsize_cache');
            return 'added';
        }
        return $result;
    }

    /**
     * Remove the watermark: put the kept original back and make every size
     * again from it, as when it was uploaded.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $keep_original Retain the verified original when re-marking.
     * @return string|WP_Error removed or unmarked.
     */
    public static function remove($attachment_id, $keep_original = false) {
        $lease = SEOProStack_Media_Storage::lease_wait();
        if (!$lease) {
            return new WP_Error('watermark_busy', __('A media batch is running; retry watermarking later.', 'seoprostack'));
        }
        try {
            return self::remove_locked($attachment_id, $keep_original);
        } finally {
            SEOProStack_Media_Storage::release($lease);
        }
    }

    /**
     * Restore implementation under the shared lease.
     *
     * @param int $attachment_id ID.
     * @param bool $keep_original Keep recovery ownership.
     * @return string|WP_Error
     */
    private static function remove_locked($attachment_id, $keep_original) {
        $attachment_id = (int) $attachment_id;
        $busy          = self::claimed_elsewhere($attachment_id);
        if ($busy) {
            return $busy;
        }
        $record = self::record($attachment_id);
        if (!$record) {
            return 'unmarked';
        }
        if (!empty($record['original_delete_failed'])) {
            return self::retry_failed_original_delete($attachment_id, $record, $keep_original);
        }
        $backup = self::prepare_remove_backup($attachment_id, $record, $keep_original);
        if (is_wp_error($backup)) {
            return $backup;
        }
        $file = get_attached_file($attachment_id);
        if (!$file) { // record_current() found it; never restore into an empty folder path.
            return new WP_Error('watermark_changed', __('This picture was edited or replaced after it was marked, so the kept original is out of date.', 'seoprostack'));
        }
        $restored = self::restore_original_files($attachment_id, $file, $backup, $record, $keep_original);
        if (is_wp_error($restored)) {
            return $restored;
        }
        return self::finalize_remove_record($attachment_id, $record, $keep_original);
    }

    /**
     * Retry deleting a kept original whose previous deletion failed.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        Watermark record.
     * @param bool  $keep_original Whether refreshing rather than removing.
     * @return string|WP_Error
     */
    private static function retry_failed_original_delete($attachment_id, array $record, $keep_original) {
        if ($keep_original) {
            return new WP_Error('watermark_original_delete', __('Retry the kept original’s failed deletion before marking this picture again.', 'seoprostack'));
        }
        $deleted = self::delete_backup($record);
        if (is_wp_error($deleted)) {
            return $deleted;
        }
        if ($attachment_id > 0) {
            delete_post_meta($attachment_id, self::META);
        }
        return 'removed';
    }

    /**
     * Ensure attachment and backup are local, current, and verified for removal.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        Watermark record (by reference).
     * @param bool  $keep_original Keep recovery ownership.
     * @return string|WP_Error Backup path.
     */
    private static function prepare_remove_backup($attachment_id, array &$record, $keep_original) {
        // record_current() reads the marked file, which Media in cloud
        // storage may have removed: bring it back first.
        $restored = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::ensure_local($attachment_id) : true;
        if (is_wp_error($restored)) {
            return $restored;
        }
        $original = class_exists('SEOProStack_Media_Storage') ? SEOProStack_Media_Storage::ensure_original_local($record) : true;
        if (is_wp_error($original)) {
            return $original;
        }
        $backup = self::backup_path($record);
        if (!$backup || !is_file($backup)) {
            return new WP_Error('watermark_no_original', __('No unmarked original was kept for this picture.', 'seoprostack'));
        }
        if (!self::record_current($attachment_id, $record) && ($keep_original || !self::restore_done($attachment_id, $backup))) {
            return new WP_Error('watermark_changed', __('This picture was edited or replaced after it was marked, so the kept original is out of date.', 'seoprostack'));
        }
        if ($keep_original) {
            $verified = self::verify_kept_original($backup, $record);
            if (is_wp_error($verified)) {
                return $verified;
            }
        }
        return $backup;
    }

    /**
     * Verify a kept original matches its recorded size and SHA-256 digest.
     *
     * @param string $backup Kept original path.
     * @param array  $record Watermark record (by reference).
     * @return true|WP_Error
     */
    private static function verify_kept_original($backup, array &$record) {
        $bytes  = (int) filesize($backup);
        $digest = hash_file('sha256', $backup);
        if (false === $digest || (isset($record['size']) && $bytes !== (int) $record['size']) || (isset($record['digest']) && $digest !== $record['digest'])) {
            return new WP_Error('watermark_original_changed', __('The kept original does not match its recorded size and SHA-256.', 'seoprostack'));
        }
        $record['size']   = $bytes;
        $record['digest'] = $digest;
        return true;
    }

    /**
     * Copy the kept original back into uploads and regenerate attachment sizes.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $file          Current attached file path.
     * @param string $backup        Kept original path.
     * @param array  $record        Watermark record (by reference).
     * @param bool   $keep_original Keep recovery ownership.
     * @return true|WP_Error
     */
    private static function restore_original_files($attachment_id, $file, $backup, array &$record, $keep_original) {
        $meta   = wp_get_attachment_metadata($attachment_id);
        $dir    = dirname($file);
        $source = $dir . '/' . $record['source'];
        if ($keep_original) {
            // Journal ownership before any public file changes. On interruption
            // either attached path may be in use, with clean or marked bytes.
            $record['remark_pending'] = true;
            $record['refresh_paths']  = array(_wp_relative_upload_path($file), _wp_relative_upload_path($source));
            unset($record['signature']);
            update_post_meta($attachment_id, self::META, $record);
            if (get_post_meta($attachment_id, self::META, true) !== $record) {
                return new WP_Error('watermark_record', __('The refresh recovery record could not be saved.', 'seoprostack'));
            }
        }
        if (!@copy($backup, $source)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled.
            return new WP_Error('watermark_restore', __('The original could not be put back.', 'seoprostack'));
        }
        self::delete_copies($source);

        // The original is back; the marked file and sizes are made again.
        foreach (self::file_names($file, is_array($meta) ? $meta : array()) as $name) {
            if ($name !== $record['source'] && is_file($dir . '/' . $name)) {
                wp_delete_file($dir . '/' . $name);
            }
        }
        update_attached_file($attachment_id, $source);
        require_once ABSPATH . 'wp-admin/includes/image.php';
        self::$lock = true;
        $new_meta   = wp_generate_attachment_metadata($attachment_id, $source);
        self::$lock = false;
        if (is_array($new_meta)) {
            wp_update_attachment_metadata($attachment_id, $new_meta);
        }
        return true;
    }

    /**
     * Finalize watermark meta and backup deletion after restoring the original.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        Watermark record.
     * @param bool  $keep_original Keep recovery ownership.
     * @return string|WP_Error
     */
    private static function finalize_remove_record($attachment_id, array $record, $keep_original) {
        if ($keep_original) {
            // Keep private-object identity and ownership throughout the refresh.
            // A failed/interrupted mark can safely restore this same original.
            $current                  = get_attached_file($attachment_id);
            $record['files']          = $current && is_file($current) ? array(wp_basename($current) => (int) filesize($current)) : array();
            $record['remark_pending'] = true;
            unset($record['signature']);
            update_post_meta($attachment_id, self::META, $record);
            return 'removed';
        }
        $deleted = self::delete_backup($record);
        if (is_wp_error($deleted)) {
            $record['original_delete_failed'] = true;
            update_post_meta($attachment_id, self::META, $record);
            do_action('seoprostack_media_files_changed', $attachment_id);
            return $deleted;
        }
        if ($attachment_id > 0) {
            delete_post_meta($attachment_id, self::META);
        }
        delete_transient('dirsize_cache');
        do_action('seoprostack_media_files_changed', $attachment_id);
        return 'removed';
    }

    /**
     * Forget an attachment's watermark: delete its kept original and record.
     * Runs when the attachment is deleted or gets a new file.
     *
     * @param int $attachment_id Attachment ID.
     */
    public static function forget($attachment_id) {
        $record = self::record($attachment_id);
        if ($record) {
            $deleted = self::delete_backup($record);
            // A durable tombstone owns other deletion failures. Keeping stale
            // attachment meta would make replacement files reuse its inventory.
            if (is_wp_error($deleted) && 'storage_original_record' === $deleted->get_error_code()) {
                $record['original_delete_failed'] = true;
                update_post_meta((int) $attachment_id, self::META, $record);
                return;
            }
            if ((int) $attachment_id > 0) {
                delete_post_meta((int) $attachment_id, self::META);
            }
        }
    }

    /**
     * An attachment's watermark record.
     *
     * @param int $attachment_id Attachment ID.
     * @return array Empty when not marked.
     */
    public static function record($attachment_id) {
        $record = get_post_meta((int) $attachment_id, self::META, true);
        if (!is_array($record) || !isset($record['files']) || !is_array($record['files']) || (empty($record['files']) && empty($record['remark_pending'])) || empty($record['source'])) {
            return array();
        }
        $record['backup'] = isset($record['backup']) ? (string) $record['backup'] : '';
        return $record;
    }

    /**
     * Freeze the mark identity and icon-date cutoff for a background refresh.
     *
     * @return array|WP_Error
     */
    public static function remark_context() {
        if (!self::enabled()) {
            return new WP_Error('watermark_off', 'Watermark pictures is off.');
        }
        $mark = self::mark();
        if (is_wp_error($mark)) {
            return $mark;
        }
        $signature = self::mark_signature($mark);
        if (is_wp_error($signature)) {
            return $signature;
        }
        $post = get_post($mark['id']);
        return array('mark_signature' => $signature, 'remark_token' => wp_generate_uuid4(), 'cutoff' => $post ? (int) strtotime($post->post_date_gmt . ' UTC') + 60 : time());
    }

    /**
     * Refresh only pre-change marked pictures, then remake format copies.
     * Existing recovery records own any intermediate unmarked files.
     *
     * @param int $id Attachment ID.
     * @param array $job Frozen context.
     * @return bool|WP_Error True needs uploading; false is outside the plan.
     */
    public static function remark_step($id, $job) {
        $valid = self::remark_validate_context($job);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $record = self::record($id);
        if (!$record) {
            return false;
        }
        if (self::skipped($id)) {
            return new WP_Error('watermark_never', 'Never watermark is set; the old mark was retained.');
        }
        $current = ($record['signature'] ?? '') === $job['mark_signature'] && empty($record['remark_pending']);
        if (!self::remark_in_scope($id, $record, $job, $current)) {
            return false;
        }
        if (!$current) {
            $applied = self::remark_apply($id, $record, $job);
            if (is_wp_error($applied)) {
                return $applied;
            }
        }
        if (SEOProStack_Nextgen_Images::enabled()) {
            $converted = SEOProStack_Nextgen_Images::convert_attachment($id, true);
            if (is_wp_error($converted)) {
                return $converted;
            }
        }
        return true;
    }

    /**
     * Whether a marked picture belongs to the active refresh job's scope.
     *
     * @param int   $id      Attachment ID.
     * @param array $record  Watermark record.
     * @param array $job     Frozen context.
     * @param bool  $current Whether the mark signature is already current.
     * @return bool
     */
    private static function remark_in_scope($id, array $record, array $job, $current) {
        if ($current) {
            return ($record['remark_job'] ?? '') === $job['remark_token'];
        }
        return !empty($record['remark_pending']) || self::record_timestamp($id, $record) <= $job['cutoff'];
    }

    /**
     * Confirm the active watermark still matches the frozen refresh job context.
     *
     * @param array $job Frozen context.
     * @return true|WP_Error
     */
    private static function remark_validate_context(array $job) {
        $context = self::remark_context();
        if (is_wp_error($context)) {
            return $context;
        }
        if ($context['mark_signature'] !== $job['mark_signature']) {
            return new WP_Error('watermark_mark_changed', 'The watermark changed during the job; restore its original settings before resuming.');
        }
        return true;
    }

    /**
     * Resolve the best available marked/backup/post timestamp for a record.
     *
     * @param int   $id     Attachment ID.
     * @param array $record Watermark record.
     * @return int
     */
    private static function record_timestamp($id, array $record) {
        if (isset($record['marked_at'])) {
            return (int) $record['marked_at'];
        }
        if (isset($record['mtime'])) {
            return (int) $record['mtime'];
        }
        $backup = self::backup_path($record);
        if ($backup && is_file($backup)) {
            return (int) filemtime($backup);
        }
        $post = get_post($id);
        return $post ? (int) strtotime($post->post_date_gmt . ' UTC') : 0;
    }

    /**
     * Re-mark one attachment under a refresh job and verify completion.
     *
     * @param int   $id     Attachment ID.
     * @param array $record Watermark record.
     * @param array $job    Frozen context.
     * @return true|WP_Error
     */
    private static function remark_apply($id, array $record, array $job) {
        if (empty($record['backup'])) {
            return new WP_Error('watermark_no_original', 'No kept original; the old mark was retained.');
        }
        // Distinguish a completed mark awaiting its upload from pictures
        // already current before this job, even within the same second.
        $record['remark_job'] = $job['remark_token'];
        update_post_meta($id, self::META, $record);
        if (get_post_meta($id, self::META, true) !== $record) {
            return new WP_Error('watermark_record', 'Cannot save refresh ownership; no files were changed.');
        }
        $result = self::add($id);
        if (is_wp_error($result)) {
            return $result;
        }
        $updated = self::record($id);
        if (!$updated || !empty($updated['remark_pending']) || ($updated['signature'] ?? '') !== $job['mark_signature']) {
            return new WP_Error('watermark_incomplete', 'The picture could not be fully re-marked.');
        }
        return true;
    }

    /**
     * Whether an interrupted unmarking already put the kept original back:
     * the attached file is byte-identical to it, so the run can carry on.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $backup        Kept original path.
     * @return bool
     */
    private static function restore_done($attachment_id, $backup) {
        $file = get_attached_file($attachment_id);
        clearstatcache();
        if (!$file || !is_file($file) || (int) filesize($file) !== (int) filesize($backup)) {
            return false;
        }
        $have = hash_file('sha256', $file);
        return false !== $have && hash_equals((string) hash_file('sha256', $backup), $have);
    }

    /**
     * Whether the attachment's file is still the one that was marked.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        record().
     * @return bool
     */
    private static function record_current($attachment_id, array $record) {
        $file = get_attached_file($attachment_id);
        $name = $file ? wp_basename($file) : '';
        clearstatcache();
        if (!empty($record['remark_pending']) && !empty($record['refresh_paths']) && is_array($record['refresh_paths'])) {
            return $file && in_array(_wp_relative_upload_path($file), $record['refresh_paths'], true);
        }
        return '' !== $name && isset($record['files'][$name]) && is_file($file) && (int) filesize($file) === (int) $record['files'][$name];
    }

    /**
     * File names of an attachment: the file, the original WordPress kept
     * and its sizes, largest first.
     *
     * @param string $file Attached file.
     * @param array  $meta Metadata.
     * @return string[]
     */
    private static function file_names($file, array $meta) {
        $names = array(wp_basename($file));
        if (!empty($meta['original_image'])) {
            $names[] = wp_basename($meta['original_image']);
        }
        $sizes = isset($meta['sizes']) && is_array($meta['sizes']) ? $meta['sizes'] : array();
        uasort($sizes, function ($a, $b) {
            return (isset($b['width']) ? (int) $b['width'] : 0) - (isset($a['width']) ? (int) $a['width'] : 0);
        });
        foreach ($sizes as $size) {
            if (!empty($size['file'])) {
                $names[] = wp_basename($size['file']);
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Delete WebP and AVIF copies of a changed file, so the old picture is
     * never sent; WebP and AVIF images makes them again.
     *
     * @param string $path File path.
     */
    private static function delete_copies($path) {
        if (class_exists('SEOProStack_Nextgen_Images')) {
            SEOProStack_Nextgen_Images::delete_copies($path);
        }
    }

    /* --------------------------------------------------------------------- */
    /* Kept originals                                                         */
    /* --------------------------------------------------------------------- */

    /**
     * The folder for unmarked originals, in uploads, with a random name so
     * its files cannot be guessed (servers such as Nginx ignore .htaccess).
     *
     * @return array|WP_Error basedir, name.
     */
    private static function originals_dir() {
        $uploads = wp_get_upload_dir();
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return new WP_Error('watermark_uploads', __('The uploads folder is not available.', 'seoprostack'));
        }
        $name = (string) get_option(self::DIR_OPTION, '');
        if (!preg_match('/^seoprostack-originals-[a-z0-9]{16}$/', $name)) {
            $name = 'seoprostack-originals-' . strtolower(wp_generate_password(16, false));
            update_option(self::DIR_OPTION, $name, false);
        }
        $dir = trailingslashit($uploads['basedir']) . $name;
        if (!is_dir($dir)) {
            if (!wp_mkdir_p($dir)) {
                return new WP_Error('watermark_originals', __('The folder for unmarked originals could not be made.', 'seoprostack'));
            }
            // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small guard files.
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
            file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            // phpcs:enable
        }
        return array('basedir' => trailingslashit($uploads['basedir']), 'name' => $name);
    }

    /**
     * Copy a file to the originals folder, in the same year/month folders.
     *
     * @param string $path File path.
     * @return string|WP_Error Path of the copy, relative to uploads.
     */
    private static function keep_original($path) {
        $dir = self::originals_dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        $relative = _wp_relative_upload_path($path);
        $subdir   = dirname($relative);
        $subdir   = '.' === $subdir || $relative === $path ? '' : '/' . $subdir;
        $target   = $dir['basedir'] . $dir['name'] . $subdir;
        if (!wp_mkdir_p($target)) {
            return new WP_Error('watermark_originals', __('The folder for unmarked originals could not be made.', 'seoprostack'));
        }
        // Not wp_unique_filename(): it also renames for WordPress's image
        // size and "-scaled" names, which do not apply here.
        // A remote-only original no longer reserves its local filename.
        // A unique suffix prevents a new upload from overwriting that object.
        $name = wp_basename($path);
        if (defined('SEOPROSTACK_MEDIA_STORAGE_ORIGINALS_BUCKET') && SEOPROSTACK_MEDIA_STORAGE_ORIGINALS_BUCKET) {
            $name = pathinfo($path, PATHINFO_FILENAME) . '-' . wp_generate_uuid4() . '.' . pathinfo($path, PATHINFO_EXTENSION);
        }
        for ($i = 1; file_exists($target . '/' . $name); $i++) {
            $name = pathinfo($path, PATHINFO_FILENAME) . '-' . $i . '.' . pathinfo($path, PATHINFO_EXTENSION);
        }
        if (!@copy($path, $target . '/' . $name)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled.
            return new WP_Error('watermark_originals', __('The unmarked original could not be kept, so the picture was not marked.', 'seoprostack'));
        }
        return ltrim($dir['name'] . $subdir . '/' . $name, '/');
    }

    /**
     * Full path of a record's kept original.
     *
     * @param array $record record().
     * @return string Empty when none.
     */
    private static function backup_path(array $record) {
        if ('' === $record['backup'] || false !== strpos($record['backup'], '..')) {
            return '';
        }
        $uploads = wp_get_upload_dir();
        return empty($uploads['basedir']) ? '' : trailingslashit($uploads['basedir']) . $record['backup'];
    }

    /**
     * Delete a record's kept original.
     *
     * @param array $record record() or a new record.
     * @return true|WP_Error
     */
    private static function delete_backup(array $record) {
        if (class_exists('SEOProStack_Media_Storage')) {
            $deleted = SEOProStack_Media_Storage::delete_original($record);
            if (is_wp_error($deleted)) {
                return $deleted;
            }
        }
        $record['backup'] = isset($record['backup']) ? (string) $record['backup'] : '';
        $path             = self::backup_path($record);
        if ($path && 0 === strpos($record['backup'], 'seoprostack-originals-') && is_file($path)) {
            wp_delete_file($path);
        }
        return true;
    }

    /* --------------------------------------------------------------------- */
    /* Media Library                                                          */
    /* --------------------------------------------------------------------- */

    /**
     * Add or Remove watermark link.
     *
     * @param array   $actions Row actions.
     * @param WP_Post $post    Attachment.
     * @return array
     */
    public static function row_action($actions, $post) {
        $link = self::link($post);
        if ('' !== $link) {
            $actions['seoprostack_watermark'] = $link;
        }
        return $actions;
    }

    /**
     * Add or Remove watermark link for one picture, or '' when neither
     * applies (not a picture, not allowed, marked without a kept original).
     *
     * @param WP_Post $post Attachment.
     * @return string HTML.
     */
    private static function link($post) {
        if (!current_user_can('edit_post', $post->ID) || !wp_attachment_is_image($post)) {
            return '';
        }
        $record = self::record($post->ID);
        if ($record) {
            if ('' === $record['backup']) {
                return '';
            }
            $op    = 'remove';
            $label = __('Remove watermark', 'seoprostack');
            /* translators: %s: attachment title */
            $aria = __('Remove the watermark from “%s”', 'seoprostack');
        } elseif (self::enabled() && !self::unmarkable($post->ID, false)) {
            $op    = 'add';
            $label = __('Add watermark', 'seoprostack');
            /* translators: %s: attachment title */
            $aria = __('Add a watermark to “%s”', 'seoprostack');
        } else {
            return '';
        }
        $url = wp_nonce_url(add_query_arg(array('action' => self::ACTION, 'op' => $op, 'attachment' => $post->ID), admin_url('admin-post.php')), self::ACTION . '_' . $post->ID);
        return sprintf('<a href="%1$s" aria-label="%2$s" data-seoprostack-watermark="%4$s">%3$s</a>', esc_url($url), esc_attr(sprintf($aria, get_the_title($post))), esc_html($label), esc_attr($op));
    }

    /**
     * Add or Remove watermark in Attachment details, which tile view shows:
     * core's tile view has no bulk actions for plugins. Only in Media →
     * Library: in a post editor's media window the link would leave the
     * editor.
     *
     * @param array   $fields Attachment fields.
     * @param WP_Post $post   Attachment.
     * @return array
     */
    public static function details_field($fields, $post) {
        $referer = wp_get_raw_referer();
        $page    = wp_doing_ajax() && $referer ? (string) wp_parse_url($referer, PHP_URL_PATH) : (isset($GLOBALS['pagenow']) ? $GLOBALS['pagenow'] : '');
        if ('upload.php' !== wp_basename($page)) {
            return $fields;
        }
        $link = self::link($post);
        if ('' !== $link) {
            $fields['seoprostack_watermark'] = array(
                'label'         => __('Watermark', 'seoprostack'),
                'input'         => 'html',
                'html'          => $link,
                'show_in_edit'  => false,
                'show_in_modal' => true,
            );
        }
        return $fields;
    }

    /**
     * Whether a picture's details say "Never watermark".
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    public static function skipped($attachment_id) {
        return '1' === (string) get_post_meta((int) $attachment_id, self::SKIP_META, true);
    }

    /**
     * "Never watermark" in a picture's details, in the Media Library and the
     * editors' media windows alike (it saves in place). Shown while Watermark
     * pictures is on, and wherever it is already ticked so it can be cleared.
     *
     * @param array   $fields Attachment fields.
     * @param WP_Post $post   Attachment.
     * @return array
     */
    public static function skip_field($fields, $post) {
        if (!current_user_can('edit_post', $post->ID) || !wp_attachment_is_image($post)) {
            return $fields;
        }
        $skipped = self::skipped($post->ID);
        if (!$skipped && !self::enabled()) {
            return $fields;
        }
        $name = 'attachments[' . (int) $post->ID . ']';
        $help = self::record($post->ID)
            ? __('It is marked now: ticked, it is never marked again, and Remove watermark takes the mark off.', 'seoprostack')
            : __('Leave this picture unmarked, also when every picture is marked or marked again.', 'seoprostack');
        $fields['seoprostack_watermark_skip'] = array(
            'label'         => __('Never watermark', 'seoprostack'),
            'input'         => 'html',
            // The hidden field says the box was shown: an unticked box
            // sends nothing, and another screen's save must not clear it.
            // The media window saves the box without redrawing its fields,
            // so the box itself hides or shows Add watermark there (its
            // rows are display: block, which the hidden attribute loses to).
            'html'          => sprintf(
                '<input type="hidden" name="%1$s[seoprostack_watermark_skip_shown]" value="1" /><label><input type="checkbox" name="%1$s[seoprostack_watermark_skip]" value="1"%2$s onchange="var f=this.closest(\'.compat-item\'),a=f&&f.querySelector(\'a[data-seoprostack-watermark=add]\'),r=a&&a.closest(\'tr\');if(r){r.style.display=this.checked?\'none\':\'\';}" /> %3$s</label>',
                esc_attr($name),
                checked($skipped, true, false),
                esc_html__('Never watermark this picture', 'seoprostack')
            ),
            'helps'         => $help,
            'show_in_edit'  => true,
            'show_in_modal' => true,
        );
        return $fields;
    }

    /**
     * Save "Never watermark" from a picture's details.
     *
     * @param array $post       Attachment post data.
     * @param array $attachment Submitted attachment fields.
     * @return array
     */
    public static function save_skip_field($post, $attachment) {
        $id = isset($post['ID']) ? (int) $post['ID'] : 0;
        if ($id < 1 || empty($attachment['seoprostack_watermark_skip_shown']) || !current_user_can('edit_post', $id)) {
            return $post;
        }
        if (!empty($attachment['seoprostack_watermark_skip'])) {
            update_post_meta($id, self::SKIP_META, '1');
        } else {
            delete_post_meta($id, self::SKIP_META);
        }
        return $post;
    }

    /**
     * admin-post.php?action=seoprostack_watermark_image
     */
    public static function handle_one() {
        $id = isset($_GET['attachment']) ? absint(wp_unslash($_GET['attachment'])) : 0;
        check_admin_referer(self::ACTION . '_' . $id);
        if (!$id || !current_user_can('edit_post', $id)) {
            wp_die(esc_html__('Sorry, you are not allowed to edit this item.', 'seoprostack'), '', array('response' => 403, 'back_link' => true));
        }
        $op     = isset($_GET['op']) && 'remove' === $_GET['op'] ? 'remove' : 'add';
        $counts = self::run(array($id), $op);
        $back   = wp_get_referer();
        wp_safe_redirect(add_query_arg($counts, $back ? $back : admin_url('upload.php?mode=list')));
        exit;
    }

    /**
     * Bulk actions on Media → Library (list view).
     *
     * @param array $actions Bulk actions.
     * @return array
     */
    public static function bulk_action($actions) {
        if (self::enabled()) {
            $actions[self::BULK_ADD] = __('Add watermark', 'seoprostack');
        }
        $actions[self::BULK_REMOVE] = __('Remove watermark', 'seoprostack');
        return $actions;
    }

    /**
     * Mark or unmark the chosen pictures.
     *
     * @param string $redirect Where to go afterwards.
     * @param string $action   Bulk action.
     * @param int[]  $ids      Attachment IDs.
     * @return string
     */
    public static function handle_bulk($redirect, $action, $ids) {
        if (self::BULK_ADD !== $action && self::BULK_REMOVE !== $action) {
            return $redirect;
        }
        $ids = array_filter(array_map('absint', (array) $ids), function ($id) {
            return current_user_can('edit_post', $id);
        });
        $counts = self::run($ids, self::BULK_REMOVE === $action ? 'remove' : 'add');
        return add_query_arg($counts, remove_query_arg(self::COUNTS, $redirect));
    }

    /**
     * Mark or unmark attachments within the time budget. The first error
     * message is kept briefly for the notice.
     *
     * @param int[]  $ids Attachment IDs.
     * @param string $op  add or remove.
     * @return array Counts and failed picture IDs for the notice.
     */
    private static function run(array $ids, $op) {
        $start  = microtime(true);
        $counts = array_fill_keys(self::COUNTS, 0);
        $counts['sps_wm_failed_ids'] = array();
        $error  = '';
        $ids    = array_values($ids);
        // Held for the whole action, so its pictures are not failed one by
        // one while a media batch runs: they wait for the background instead.
        $lease  = SEOProStack_Media_Storage::lease_wait();
        try {
            foreach ($ids as $i => $id) {
                if ($lease && self::more_time($start, self::BUDGET)) {
                    $error = self::apply($id, $op, $counts, $error);
                    continue;
                }
                // The rest are changed in the background, unless another
                // batch is running.
                $rest = array_slice($ids, $i);
                if (self::queue($op, $rest)) {
                    $counts['sps_wm_queued'] = count($rest);
                } else {
                    $counts['sps_wm_left'] = count($rest);
                }
                break;
            }
        } finally {
            if ($lease) {
                SEOProStack_Media_Storage::release($lease);
            }
        }
        if ($error) {
            set_transient('seoprostack_watermark_error_' . get_current_user_id(), array('error' => $error, 'op' => $op, 'counts' => $counts), 5 * MINUTE_IN_SECONDS);
        }
        return $counts;
    }

    /**
     * Mark, mark again or unmark one picture, and count the result.
     *
     * @param int                $id     Attachment ID.
     * @param string             $op     add, again or remove.
     * @param array              $counts Counts and capped failed picture IDs.
     * @param string             $error  First error message so far.
     * @param bool               $unleased Mark a claimed, unmarked picture without the lease (add_unleased()).
     * @return string First error message so far.
     */
    private static function apply($id, $op, array &$counts, $error, $unleased = false) {
        if ('remove' !== $op && !self::enabled()) {
            $counts['sps_wm_skipped']++;
            return $error;
        }
        if ('remove' === $op) {
            $status = self::remove($id);
        } else {
            $status = $unleased ? self::add_unleased($id) : self::add($id);
        }
        if (is_wp_error($status)) {
            // Pictures that are not for marking are skipped, not failed.
            if ('remove' !== $op && self::unmarkable($id)) {
                $counts['sps_wm_skipped']++;
                return $error;
            }
            $counts['sps_wm_failed']++;
            if (count($counts['sps_wm_failed_ids'] ?? array()) < self::FAILED_LIMIT && !in_array($id, $counts['sps_wm_failed_ids'] ?? array(), true)) {
                $counts['sps_wm_failed_ids'][] = $id;
            }
            return $error ? $error : $status->get_error_message();
        }
        if ('added' === $status) {
            $counts['sps_wm_added']++;
        } elseif ('removed' === $status) {
            $counts['sps_wm_removed']++;
        } elseif ('unmarked' === $status) {
            $counts['sps_wm_unmarked']++;
        } else {
            $counts['sps_wm_skipped']++;
        }
        return $error;
    }

    /* --------------------------------------------------------------------- */
    /* Background batches                                                     */
    /* --------------------------------------------------------------------- */

    /**
     * The batch in progress, or the last one for a day after it ended.
     *
     * @return array Empty when none: op (add, again, remove), ids (pictures
     *               chosen; null for the whole library), last (last ID
     *               looked at), total, done, counts (including the first
     *               FAILED_LIMIT sps_wm_failed_ids), error, ended.
     */
    public static function job() {
        $job = get_option(self::JOB);
        if (!is_array($job) || empty($job['op'])) {
            return array();
        }
        if (!empty($job['ended']) && $job['ended'] < time() - DAY_IN_SECONDS) {
            delete_option(self::JOB);
            return array();
        }
        return $job;
    }

    /**
     * Whether a picture's mark is still to come, so its clean files must not
     * be published or converted yet: a runner or a new upload's request is
     * marking it now (claimed()), its queued mark is still to come, or the
     * running Mark every picture batch, or a batch marking chosen pictures,
     * has still to reach it. Only while a batch that can mark it runs: one
     * stopped or ended leaves the picture as an unmarked upload. Callers
     * that act on the answer clear the picture's meta cache first.
     *
     * @param int $id Attachment ID.
     * @return bool
     */
    public static function mark_queued($id) {
        $id = (int) $id;
        if (self::claimed($id)) {
            return true;
        }
        $job  = self::fresh_job();
        $open = $job && empty($job['ended']);
        if (get_post_meta($id, self::QUEUED_META, true)) {
            if ($open && 'remove' !== $job['op']) {
                return true;
            }
            if ($id > 0) {
                delete_post_meta($id, self::QUEUED_META);
            }
        }
        if (!$open || 'add' !== $job['op']) {
            return false;
        }
        if (is_array($job['ids'])) {
            return in_array($id, array_map('intval', $job['ids']), true);
        }
        // library_next('add') takes pictures with no record, in ID order.
        return $id > (int) $job['last'] && !metadata_exists('post', $id, self::META);
    }

    /**
     * The last picture a running Mark every picture batch has taken, or -1
     * when none runs. Pictures after it with no record are still to be
     * marked, so queue queries can leave them out (mark_queued() says the
     * same of one picture) instead of paging past each of them.
     *
     * @return int
     */
    public static function library_cursor() {
        $job = self::fresh_job();
        return $job && empty($job['ended']) && 'add' === $job['op'] && !is_array($job['ids']) ? max(0, (int) $job['last']) : -1;
    }

    /**
     * Whether a runner or a new upload's request is marking the picture now.
     *
     * @param int $id Attachment ID.
     * @return bool
     */
    public static function claimed($id) {
        return (bool) self::live_claims((int) $id, '');
    }

    /**
     * Claim a picture for marking outside the media lease. Each claim is its
     * own post meta row, so a request only ever removes its own.
     *
     * @param int $id Attachment ID.
     * @return string The claim, for unclaim().
     */
    private static function claim($id) {
        $id    = (int) $id;
        $value = (time() + self::CLAIM_TTL) . ' ' . wp_generate_uuid4();
        add_post_meta($id, self::CLAIM_META, $value);
        self::$claims[$id] = $value;
        return $value;
    }

    /**
     * End this request's claim on a picture.
     *
     * @param int    $id    Attachment ID.
     * @param string $value claim().
     */
    private static function unclaim($id, $value) {
        $id = (int) $id;
        if ($id > 0) {
            delete_post_meta($id, self::CLAIM_META, $value);
        }
        if (isset(self::$claims[$id]) && self::$claims[$id] === $value) {
            unset(self::$claims[$id]);
        }
    }

    /**
     * Refuse to change a picture another request is marking.
     *
     * @param int $id Attachment ID.
     * @return WP_Error|null
     */
    private static function claimed_elsewhere($id) {
        $id = (int) $id;
        wp_cache_delete($id, 'post_meta');
        if (!self::live_claims($id, self::$claims[$id] ?? '')) {
            return null;
        }
        return new WP_Error('watermark_busy', __('Another batch is marking this picture; retry watermarking later.', 'seoprostack'));
    }

    /**
     * A picture's live claims, except one; expired ones are deleted.
     *
     * @param int    $id     Attachment ID.
     * @param string $except Claim to leave out ('' for none).
     * @return string[]
     */
    private static function live_claims($id, $except) {
        $live = array();
        foreach ((array) get_post_meta($id, self::CLAIM_META, false) as $value) {
            $value = (string) $value;
            if ((int) strtok($value, ' ') < time()) {
                // Left by a PHP that stopped mid-mark.
                if ($id > 0) {
                    delete_post_meta($id, self::CLAIM_META, $value);
                }
            } elseif ($value !== $except) {
                $live[] = $value;
            }
        }
        return $live;
    }

    /**
     * The batch and its stored value, read past the options cache: runners
     * in other requests change it.
     *
     * @return array{0:array,1:string}|null
     */
    private static function read_job() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read past the options cache: other runners change the job.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::JOB));
        if (!is_string($raw)) {
            return null;
        }
        $job = maybe_unserialize($raw);
        return is_array($job) && !empty($job['op']) ? array($job, $raw) : null;
    }

    /**
     * The batch for checks made picture by picture (mark_queued()), read
     * from the database at most every five seconds: long-running batches
     * would otherwise keep a copy from before the batch started, moved on or
     * ended.
     *
     * @return array
     */
    private static function fresh_job() {
        $now = microtime(true);
        if ($now - self::$job_read['at'] >= 5) {
            $read            = self::read_job();
            self::$job_read = array('at' => $now, 'job' => $read ? $read[0] : array());
        }
        return self::$job_read['job'];
    }

    /**
     * Change the batch with a compare-and-swap, so runners, bulk actions and
     * Stop changing it at once never write over each other's changes, as
     * update_option() would (a picture taken twice, or counts lost).
     *
     * @param callable $change Gets the job; returns it changed, or null to leave it.
     * @return array The job after the change, or as read when left alone;
     *               empty when there is none, or it kept changing under us.
     */
    private static function change_job(callable $change) {
        global $wpdb;
        self::$job_read['at'] = 0.0;
        for ($try = 0; $try < 20; $try++) {
            $read = self::read_job();
            if (!$read) {
                return array();
            }
            $new = $change($read[0]);
            if (!is_array($new) || $new === $read[0]) {
                return $read[0];
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- compare-and-swap; the options API cannot.
            $saved = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = %s", maybe_serialize($new), self::JOB, $read[1]));
            wp_cache_delete(self::JOB, 'options');
            if (1 === $saved) {
                return $new;
            }
            usleep(wp_rand(5000, 50000));
        }
        return array();
    }

    /**
     * Most parts of the background batch that run at once on this site,
     * each on its own pictures (default 1, at most 8). More help only where
     * more than one process runs the batch (WP-Cron beside WP-CLI loops, or
     * several WP-CLI processes) and the server has cores to spare: each
     * marks one picture at a time.
     *
     * @return int
     */
    private static function runners() {
        /**
         * Filter how many background watermark runners may mark at once.
         *
         * @param int $runners Default 1; 1 to 8.
         */
        return max(1, min(8, (int) apply_filters('seoprostack_watermark_runners', 1)));
    }

    /**
     * Take a free runner slot (a lease row, SEOProStack_Media_Storage::lease()).
     *
     * @return array{0:string,1:string}|null Slot name and lease.
     */
    private static function take_slot() {
        $runners = self::runners();
        for ($i = 1; $i <= $runners; $i++) {
            $lease = SEOProStack_Media_Storage::lease(self::SLOT . $i);
            if ('' !== $lease) {
                return array(self::SLOT . $i, $lease);
            }
        }
        return null;
    }

    /**
     * Take the media lease, waiting while the part has time: storage and
     * other runners hold it only for their own bounded steps.
     *
     * @param float $start Part start.
     * @return string The lease; empty when the part ran out of time.
     */
    private static function wait_lease($start) {
        do {
            $lease = SEOProStack_Media_Storage::lease();
            if ('' !== $lease) {
                return $lease;
            }
            usleep(250000);
        } while (self::more_time($start, self::BUDGET));
        return '';
    }

    /**
     * Whether a batch is in progress.
     *
     * @return bool
     */
    private static function running() {
        $job = self::job();
        return $job && empty($job['ended']);
    }

    /**
     * Start a batch.
     *
     * @param string     $op  add, again or remove.
     * @param int[]|null $ids Pictures chosen; null for the whole library.
     * @return bool False when another batch is running.
     */
    private static function start($op, $ids = null) {
        if (self::running()) {
            return false;
        }
        $total = null === $ids ? self::library_count($op) : count($ids);
        update_option(self::JOB, array(
            'op'      => $op,
            'ids'     => null === $ids ? null : array_values(array_map('intval', $ids)),
            'last'    => 0,
            'total'   => $total,
            'done'    => 0,
            'counts'  => array_merge(array_fill_keys(self::COUNTS, 0), array('sps_wm_failed_ids' => array())),
            'error'   => '',
            'started' => time(),
            'ended'   => 0,
        ), false);
        self::schedule(0);
        return true;
    }

    /**
     * Pictures a bulk action ran out of time for: add them to the running
     * batch when it does the same to chosen pictures, or start one.
     *
     * @param string $op  add or remove.
     * @param int[]  $ids Attachment IDs.
     * @return bool False when a different batch is running.
     */
    private static function queue($op, array $ids) {
        $added = false;
        $job   = self::change_job(function (array $job) use ($op, $ids, &$added) {
            $added = false;
            if (!empty($job['ended']) || $job['op'] !== $op || !is_array($job['ids'])) {
                return null;
            }
            $job['ids']    = array_values(array_unique(array_merge($job['ids'], array_map('intval', $ids))));
            $job['total'] += count($ids);
            $added         = true;
            return $job;
        });
        if ($added) {
            self::schedule(0);
            return true;
        }
        if ($job && empty($job['ended'])) {
            return false;
        }
        return self::start($op, $ids);
    }

    /**
     * Schedule the next batch unless one is due.
     *
     * @param int $delay Seconds from now.
     * @return bool Whether an event exists or was successfully scheduled.
     */
    public static function schedule($delay) {
        if (wp_next_scheduled(self::HOOK)) {
            return true;
        }
        return true === wp_schedule_single_event(time() + (int) $delay, self::HOOK);
    }

    /**
     * Plugin deactivated: stop the batch in progress.
     *
     * @param bool $network_wide Deactivated for the whole network.
     */
    public static function deactivate($network_wide = false) {
        self::stop();
        wp_clear_scheduled_hook(self::PRODUCTS_HOOK);
    }

    /**
     * Stop the batch in progress. Pictures already changed stay changed;
     * runners finish the picture they are marking, then stop.
     */
    private static function stop() {
        wp_clear_scheduled_hook(self::HOOK);
        self::change_job(function (array $job) {
            if (!empty($job['ended'])) {
                return null;
            }
            $job['ended']   = time();
            $job['stopped'] = true;
            return $job;
        });
    }

    /**
     * Next pictures of the whole library for a batch, after the last one
     * looked at: unmarked pictures to mark, marked ones to mark again or
     * unmark.
     *
     * @param string $op    add, again or remove.
     * @param int    $after Last ID looked at.
     * @param int    $limit Most to return.
     * @return int[]
     */
    private static function library_next($op, $after, $limit) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- paged by ID, so pictures that change are not skipped or repeated.
        if ('add' === $op) {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND m.meta_id IS NULL AND p.ID > %d ORDER BY p.ID LIMIT %d",
                self::META,
                $wpdb->esc_like('image/') . '%',
                (int) $after,
                (int) $limit
            ));
        } else {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.ID > %d ORDER BY p.ID LIMIT %d",
                self::META,
                (int) $after,
                (int) $limit
            ));
        }
        // phpcs:enable
        return array_map('intval', $ids);
    }

    /**
     * How many pictures of the whole library a batch would look at.
     *
     * @param string $op add, again or remove.
     * @return int
     */
    private static function library_count($op) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- one count when a batch starts or on the settings screen.
        $marked = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment'",
            self::META
        ));
        if ('add' !== $op) {
            return $marked;
        }
        $all = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s",
            $wpdb->esc_like('image/') . '%'
        ));
        // phpcs:enable
        return max(0, $all - $marked);
    }

    /**
     * WP-Cron: work through the batch for up to BUDGET seconds, then
     * schedule the next part. Up to runners() parts run at once, each on
     * its own pictures; a part that stops PHP frees its slot when the
     * slot's lease expires.
     */
    public static function run_batch() {
        $read = self::read_job();
        if (!$read || !empty($read[0]['ended'])) {
            return;
        }
        $slot = self::take_slot();
        if (!$slot) {
            self::schedule(30);
            return;
        }
        try {
            self::run_part();
        } finally {
            SEOProStack_Media_Storage::release($slot[1], $slot[0]);
        }
    }

    /**
     * One bounded part of the batch. The media lease is taken for each
     * picture, not the whole part, so storage batches run between pictures:
     * a picture with no mark yet holds it only while it is taken and its
     * removed files come back, and is marked under its claim instead.
     */
    private static function run_part() {
        $read = self::read_job();
        if (!$read || !empty($read[0]['ended'])) {
            return;
        }
        if ('remove' !== $read[0]['op']) {
            $mark = self::enabled() ? self::mark() : new WP_Error('watermark_off', __('Watermark pictures was switched off.', 'seoprostack'));
            if (is_wp_error($mark)) {
                $message = $mark->get_error_message();
                self::change_job(function (array $job) use ($message) {
                    if (!empty($job['ended'])) {
                        return null;
                    }
                    $job['error'] = $message;
                    $job['ended'] = time();
                    return $job;
                });
                return;
            }
        }
        // Next part first, so a picture that stops PHP does not stop the batch.
        self::schedule(30);
        $start = microtime(true);
        $state = 'done';
        while ('done' === $state && self::more_time($start, self::BUDGET)) {
            $state = self::part_step($start);
        }
        if ('end' === $state) {
            // Done, or stopped from the settings screen meanwhile.
            wp_clear_scheduled_hook(self::HOOK);
        } elseif ('done' === $state) {
            wp_clear_scheduled_hook(self::HOOK);
            self::schedule(0);
        }
        // "wait": the media lease stayed busy; the next part in 30 seconds.
    }

    /**
     * One picture of the batch: take the next one under the media lease,
     * mark it (without the lease when it has no mark yet), then add its
     * result to the batch.
     *
     * @param float $start Part start.
     * @return string done (a picture was dealt with), wait (the media lease
     *                stayed busy) or end (the batch ended or was stopped).
     */
    private static function part_step($start) {
        $read = self::read_job();
        if (!$read || !empty($read[0]['ended'])) {
            return 'end';
        }
        $lease = self::wait_lease($start);
        if ('' === $lease) {
            return 'wait';
        }
        $counts = array_merge(array_fill_keys(self::COUNTS, 0), array('sps_wm_failed_ids' => array()));
        try {
            $claim = self::claim_next();
            if (!$claim) {
                // Ended or stopped; or the job kept changing under us, when
                // the next part tries again.
                $read = self::read_job();
                return !$read || !empty($read[0]['ended']) ? 'end' : 'wait';
            }
            $error = '';
            if ('' === $claim['token']) {
                // A new upload its own request is marking (claim_upload()).
                $counts['sps_wm_skipped']++;
            } else {
                $unleased = 'add' === $claim['op'] && self::enabled() && !self::record($claim['id']);
                if ($unleased) {
                    // Removed files come back under the lease; the claim then keeps
                    // removal and uploads away until the mark is done.
                    SEOProStack_Media_Storage::ensure_local($claim['id']);
                    SEOProStack_Media_Storage::release($lease);
                    $lease = '';
                }
                $error = self::apply($claim['id'], $claim['op'], $counts, '', $unleased);
            }
        } finally {
            if ('' !== $lease) {
                SEOProStack_Media_Storage::release($lease);
            }
        }
        self::record_step_progress($counts, $error);
        // Marked, left alone or failed (and listed to retry): storage may go on.
        if ($claim['id'] > 0) {
            delete_post_meta($claim['id'], self::QUEUED_META);
        }
        if ('' !== $claim['token']) {
            self::unclaim($claim['id'], $claim['token']);
        }
        wp_cache_flush_runtime();
        return 'done';
    }

    /**
     * Merge one step's counts and first error into the batch job option.
     *
     * @param array  $counts Step counts.
     * @param string $error  Step error message.
     */
    private static function record_step_progress(array $counts, $error) {
        self::change_job(function (array $job) use ($counts, $error) {
            foreach (self::COUNTS as $key) {
                $job['counts'][$key] = (int) ($job['counts'][$key] ?? 0) + (int) $counts[$key];
            }
            $failed = array_map('intval', (array) ($job['counts']['sps_wm_failed_ids'] ?? array()));
            foreach ($counts['sps_wm_failed_ids'] as $failed_id) {
                if (count($failed) < self::FAILED_LIMIT && !in_array((int) $failed_id, $failed, true)) {
                    $failed[] = (int) $failed_id;
                }
            }
            $job['counts']['sps_wm_failed_ids'] = $failed;
            if ('' === (string) ($job['error'] ?? '') && '' !== $error) {
                $job['error'] = $error;
            }
            $job['progress'] = time();
            return $job;
        });
    }

    /**
     * Take the batch's next picture, with a compare-and-swap on the job so
     * two runners never take the same one, and claim it. Saved before the
     * picture is marked, so one that stops PHP is not tried again at the
     * start of every part. Called under the media lease, which storage holds
     * while it checks claims, so it never sees a picture taken but not yet
     * claimed.
     *
     * @return array{id:int,op:string,token:string}|null Null when the batch
     *         has ended (now, when no picture is left) or was stopped.
     */
    private static function claim_next() {
        $id  = 0;
        $op  = '';
        $job = self::change_job(function (array $job) use (&$id, &$op) {
            return self::advance_job_cursor($job, $id, $op);
        });
        // A job that kept changing under us comes back empty: take nothing.
        if (!$id || !$job || !empty($job['ended']) || (int) $job['last'] !== $id) {
            return null;
        }
        // A new upload claimed by its own request (claim_upload()) is marked
        // there: taken without a claim (token ''), so the batch leaves it.
        wp_cache_delete($id, 'post_meta');
        return array('id' => $id, 'op' => $op, 'token' => self::claimed($id) ? '' : self::claim($id));
    }

    /**
     * Pop the next attachment ID from a batch job array, or mark it ended.
     *
     * @param array  $job Job state.
     * @param int    $id  Selected attachment ID (by reference).
     * @param string $op  Job operation (by reference).
     * @return array|null Updated job, or null if already ended.
     */
    private static function advance_job_cursor(array $job, &$id, &$op) {
        $id = 0;
        if (!empty($job['ended'])) {
            return null;
        }
        $op = (string) $job['op'];
        if (is_array($job['ids'])) {
            $id = $job['ids'] ? (int) array_shift($job['ids']) : 0;
        } else {
            $next = self::library_next($op, (int) $job['last'], 1);
            $id   = $next ? $next[0] : 0;
        }
        if ($id) {
            $job['last'] = $id;
            $job['done']++;
        } else {
            $job['ended'] = time();
        }
        $job['total'] = max((int) $job['total'], (int) $job['done']);
        return $job;
    }

    /**
     * admin-post.php?action=seoprostack_watermark_job: start or stop a batch
     * for the whole library from the settings card.
     */
    public static function handle_job() {
        check_admin_referer(self::JOB_ACTION);
        if (!current_user_can('manage_options') || !current_user_can('upload_files')) {
            wp_die(esc_html__('Sorry, you are not allowed to change pictures.', 'seoprostack'), '', array('response' => 403, 'back_link' => true));
        }
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        if ('stop' === $op) {
            self::stop();
        } elseif ('retry' === $op || 'retry_selection' === $op) {
            self::retry_job($op);
        } elseif (self::can_start_job($op)) {
            self::start($op);
        }
        wp_safe_redirect(admin_url('options-general.php?page=seoprostack&tab=media'));
        exit;
    }

    /**
     * Whether a batch operation is allowed to start under current settings.
     *
     * @param string $op Batch operation name.
     * @return bool
     */
    private static function can_start_job($op) {
        if ('remove' === $op) {
            return true;
        }
        return in_array($op, array('add', 'again'), true) && self::enabled();
    }

    /**
     * Retry server-recorded failed pictures from the last batch or bulk selection.
     *
     * @param string $op retry or retry_selection.
     */
    private static function retry_job($op) {
        $key = 'seoprostack_watermark_error_' . get_current_user_id();
        $job = 'retry' === $op ? self::job() : get_transient($key);
        if (!is_array($job)) {
            return;
        }
        // Retry only server-recorded failures, never IDs supplied by a request.
        $job_op = self::retryable_job_op($job, $op);
        if ('' === $job_op) {
            return;
        }
        $ids = self::editable_failed_ids($job);
        // An empty selection must never become a whole-library batch.
        if ($ids && self::start($job_op, $ids) && 'retry_selection' === $op) {
            delete_transient($key);
        }
    }

    /**
     * Return the validated batch operation for a retryable job record, or empty string.
     *
     * @param array  $job Stored job record.
     * @param string $op  retry or retry_selection.
     * @return string
     */
    private static function retryable_job_op(array $job, $op) {
        if ('retry_selection' !== $op && empty($job['ended'])) {
            return '';
        }
        if (!isset($job['op']) || !is_string($job['op']) || !self::can_start_job($job['op'])) {
            return '';
        }
        return $job['op'];
    }

    /**
     * Attachment IDs from a job's recorded failures that the current user may edit.
     *
     * @param array $job Stored job record.
     * @return int[]
     */
    private static function editable_failed_ids(array $job) {
        $failed = isset($job['counts']['sps_wm_failed_ids']) && is_array($job['counts']['sps_wm_failed_ids'])
            ? $job['counts']['sps_wm_failed_ids']
            : array();
        return array_values(array_filter(array_map('absint', $failed), function ($id) {
            return $id && current_user_can('edit_post', $id);
        }));
    }

    /**
     * admin-ajax.php?action=seoprostack_watermark_progress: the batch's
     * progress for the settings card, which asks every few seconds.
     */
    public static function ajax_progress() {
        check_ajax_referer(self::JOB_ACTION);
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }
        $next = wp_next_scheduled(self::HOOK);
        if ($next && $next <= time() && function_exists('spawn_cron')) {
            // Sites with few visitors: keep the batch going while someone watches.
            spawn_cron();
        }
        $job = self::job();
        wp_send_json_success(array(
            'text'    => $job ? self::progress_text($job) : '',
            'running' => $job && empty($job['ended']),
            'retry'   => $job && !empty($job['ended']) && !empty($job['counts']['sps_wm_failed_ids']),
        ));
    }

    /**
     * What the batch is doing or did.
     *
     * @param array $job job().
     * @return string
     */
    private static function progress_text(array $job) {
        $names = array(
            'add'    => __('Marking pictures', 'seoprostack'),
            'again'  => __('Marking pictures again with the current settings', 'seoprostack'),
            'remove' => __('Removing watermarks', 'seoprostack'),
        );
        $name   = isset($names[$job['op']]) ? $names[$job['op']] : '';
        $counts = $job['counts'];
        $parts  = array();
        if (empty($job['ended'])) {
            /* translators: 1: what is being done, 2: pictures looked at, 3: all pictures */
            $parts[] = sprintf(__('%1$s: %2$s of %3$s.', 'seoprostack'), $name, number_format_i18n((int) $job['done']), number_format_i18n(max((int) $job['done'], (int) $job['total'])));
        } elseif (!empty($job['stopped'])) {
            /* translators: 1: what was being done, 2: pictures looked at, 3: all pictures */
            $parts[] = sprintf(__('%1$s: stopped after %2$s of %3$s.', 'seoprostack'), $name, number_format_i18n((int) $job['done']), number_format_i18n(max((int) $job['done'], (int) $job['total'])));
        } else {
            /* translators: %s: what was done */
            $parts[] = sprintf(__('%s: done.', 'seoprostack'), $name);
        }
        if ($counts['sps_wm_added']) {
            /* translators: %s: number of pictures */
            $parts[] = sprintf(_n('%s marked.', '%s marked.', $counts['sps_wm_added'], 'seoprostack'), number_format_i18n($counts['sps_wm_added']));
        }
        if ($counts['sps_wm_removed']) {
            /* translators: %s: number of pictures */
            $parts[] = sprintf(_n('%s unmarked.', '%s unmarked.', $counts['sps_wm_removed'], 'seoprostack'), number_format_i18n($counts['sps_wm_removed']));
        }
        if ($counts['sps_wm_skipped']) {
            /* translators: %s: number of pictures */
            $parts[] = sprintf(_n('%s left alone.', '%s left alone.', $counts['sps_wm_skipped'], 'seoprostack'), number_format_i18n($counts['sps_wm_skipped']));
        }
        if ($counts['sps_wm_failed']) {
            /* translators: %s: number of pictures */
            $parts[] = sprintf(_n('%s could not be changed.', '%s could not be changed.', $counts['sps_wm_failed'], 'seoprostack'), number_format_i18n($counts['sps_wm_failed']));
            $parts[] = self::failed_text($counts);
        }
        if (!empty($job['error'])) {
            $parts[] = (string) $job['error'];
        }
        return implode(' ', $parts);
    }

    /**
     * Identify the recorded failures and make the retention limit explicit.
     *
     * @param array $counts Counts and failed picture IDs.
     * @return string
     */
    private static function failed_text(array $counts) {
        $ids = $counts['sps_wm_failed_ids'] ?? array();
        if (!$ids) {
            return '';
        }
        /* translators: %s: comma-separated attachment IDs, at most 100 */
        $text = sprintf(__('Failed picture IDs: %s.', 'seoprostack'), implode(', ', array_map('absint', $ids)));
        if ($counts['sps_wm_failed'] > count($ids)) {
            $text .= ' ' . __('Only the first 100 failed pictures are listed and available to retry here.', 'seoprostack');
        }
        return $text;
    }

    /**
     * The settings card's batch part: progress and Stop, or the buttons that
     * start a batch for the whole library.
     */
    private static function panel_batch() {
        if (!current_user_can('manage_options') || !current_user_can('upload_files')) {
            return;
        }
        $job     = self::job();
        $running = $job && empty($job['ended']);
        echo '<div class="sps-panel-note"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="sps-watermark-batch">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::JOB_ACTION) . '" />';
        wp_nonce_field(self::JOB_ACTION);
        if ($job) {
            echo '<p class="sps-watermark-batch__progress" aria-live="polite">' . esc_html(self::progress_text($job)) . '</p>';
        }
        if ($running) {
            echo '<p class="sps-watermark-batch__stop"><button type="submit" name="op" value="stop" class="button">' . esc_html__('Stop', 'seoprostack') . '</button></p>';
        }
        echo '<p class="sps-watermark-batch__retry"' . (!$running && !empty($job['counts']['sps_wm_failed_ids']) ? '' : ' hidden') . '><button type="submit" name="op" value="retry" class="button">' . esc_html__('Try these again', 'seoprostack') . '</button></p>';
        self::render_batch_buttons(self::panel_batch_buttons($running), $running);
        echo '</form>';
        if ($running) {
            // Progress every few seconds while the batch runs.
            $url = add_query_arg(array('action' => 'seoprostack_watermark_progress', '_ajax_nonce' => wp_create_nonce(self::JOB_ACTION)), admin_url('admin-ajax.php'));
            printf(
                '<script>(function(){var u=%s,f=document.querySelector(".sps-watermark-batch");if(!f){return;}var p=f.querySelector(".sps-watermark-batch__progress"),s=f.querySelector(".sps-watermark-batch__stop"),b=f.querySelector(".sps-watermark-batch__start"),a=f.querySelector(".sps-watermark-batch__retry");function t(){fetch(u,{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(r){if(!r||!r.success){return;}if(p){p.textContent=r.data.text;}if(r.data.running){setTimeout(t,5000);return;}if(s){s.hidden=true;}if(b){b.hidden=false;}if(a){a.hidden=!r.data.retry;}}).catch(function(){setTimeout(t,15000);});}setTimeout(t,5000);})();</script>',
                wp_json_encode($url)
            );
        }
        echo '</div>';
    }

    /**
     * Build the available whole-library batch action buttons.
     *
     * @param bool $running Whether a batch is currently running.
     * @return array<string,string>
     */
    private static function panel_batch_buttons($running) {
        // While a batch runs, the buttons it makes useful are ready for when
        // it ends, so the open panel does not need reloading.
        $buttons = array();
        $marked  = $running ? 1 : self::library_count('remove');
        $can     = self::enabled() && !is_wp_error(self::mark());
        if ($can && ($running || self::library_count('add'))) {
            $buttons['add'] = __('Mark every picture', 'seoprostack');
        }
        if ($can && $marked) {
            $buttons['again'] = __('Mark again only marked pictures', 'seoprostack');
        }
        if ($marked) {
            $buttons['remove'] = __('Remove every watermark', 'seoprostack');
        }
        return $buttons;
    }

    /**
     * Render the whole-library batch start buttons container.
     *
     * @param array<string,string> $buttons Action => label map.
     * @param bool                 $running Whether a batch is currently running.
     */
    private static function render_batch_buttons(array $buttons, $running) {
        if (!$buttons) {
            return;
        }
        echo '<div class="sps-watermark-batch__start"' . ($running ? ' hidden' : '') . '><p>' . esc_html__('For the whole Media Library, in the background. Pictures without a kept original cannot be marked again or unmarked.', 'seoprostack') . '</p><p>';
        foreach ($buttons as $op => $label) {
            printf('<button type="submit" name="op" value="%1$s" class="button"%3$s>%2$s</button> ', esc_attr($op), esc_html($label), 'remove' === $op ? ' onclick="return confirm(this.dataset.confirm)" data-confirm="' . esc_attr__('Remove the watermark from every marked picture, putting the kept originals back?', 'seoprostack') . '"' : '');
        }
        echo '</p></div>';
    }

    /**
     * Result notice on Media → Library.
     */
    public static function notice() {
        if (!isset($_GET['sps_wm_added'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            return;
        }
        list($parts, $retry, $type) = self::notice_parts();
        printf('<div class="notice notice-%1$s is-dismissible"><p>%2$s</p>', esc_attr($type), esc_html(implode(' ', $parts)));
        if ($retry && current_user_can('manage_options') && current_user_can('upload_files')) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::JOB_ACTION) . '" />';
            wp_nonce_field(self::JOB_ACTION);
            echo '<p><button type="submit" name="op" value="retry_selection" class="button">' . esc_html__('Try these again', 'seoprostack') . '</button></p></form>';
        }
        echo '</div>';
    }

    /**
     * Build the result notice message parts, retry flag and notice type.
     *
     * @return array{0:string[],1:bool,2:string}
     */
    private static function notice_parts() {
        $counts = array();
        foreach (self::COUNTS as $key) {
            $counts[$key] = isset($_GET[$key]) ? absint(wp_unslash($_GET[$key])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        }
        $parts    = array();
        $removing = $counts['sps_wm_removed'] || $counts['sps_wm_unmarked'];
        if ($counts['sps_wm_added'] || !$removing) {
            /* translators: %d: number of pictures */
            $parts[] = sprintf(_n('%d picture marked.', '%d pictures marked.', $counts['sps_wm_added'], 'seoprostack'), $counts['sps_wm_added']);
        }
        if ($removing) {
            /* translators: %d: number of pictures */
            $parts[] = sprintf(_n('Watermark removed from %d picture.', 'Watermark removed from %d pictures.', $counts['sps_wm_removed'], 'seoprostack'), $counts['sps_wm_removed']);
        }
        if ($counts['sps_wm_unmarked']) {
            /* translators: %d: number of pictures */
            $parts[] = sprintf(_n('%d had no watermark.', '%d had no watermark.', $counts['sps_wm_unmarked'], 'seoprostack'), $counts['sps_wm_unmarked']);
        }
        if ($counts['sps_wm_skipped']) {
            /* translators: %d: number of pictures */
            $parts[] = sprintf(_n('%d was left alone: too small, or not a picture that is marked.', '%d were left alone: too small, or not pictures that are marked.', $counts['sps_wm_skipped'], 'seoprostack'), $counts['sps_wm_skipped']);
        }
        $retry = self::append_notice_failures($counts['sps_wm_failed'], $parts);
        if ($counts['sps_wm_left']) {
            /* translators: %d: number of pictures */
            $parts[] = sprintf(_n('%d was left for lack of time, and another batch is running: select it and try again when that one is done.', '%d were left for lack of time, and another batch is running: select them and try again when that one is done.', $counts['sps_wm_left'], 'seoprostack'), $counts['sps_wm_left']);
        }
        if ($counts['sps_wm_queued']) {
            /* translators: %d: number of pictures */
            $parts[] = sprintf(_n('%d more is changed in the background; progress is on the settings card.', '%d more are changed in the background; progress is on the settings card.', $counts['sps_wm_queued'], 'seoprostack'), $counts['sps_wm_queued']);
        }
        $type = $counts['sps_wm_failed'] || $counts['sps_wm_left'] ? 'warning' : 'success';
        return array($parts, $retry, $type);
    }

    /**
     * Append failure count and stored error details to notice parts.
     *
     * @param int      $failed_count Number of failed pictures.
     * @param string[] $parts        Notice message parts (by reference).
     * @return bool Whether a retry button should be offered.
     */
    private static function append_notice_failures($failed_count, array &$parts) {
        if (!$failed_count) {
            return false;
        }
        /* translators: %d: number of pictures */
        $parts[] = sprintf(_n('%d could not be changed.', '%d could not be changed.', $failed_count, 'seoprostack'), $failed_count);
        $error   = get_transient('seoprostack_watermark_error_' . get_current_user_id());
        $retry   = false;
        if (is_array($error)) {
            $parts[] = self::failed_text($error['counts']);
            $retry   = !empty($error['counts']['sps_wm_failed_ids']) && !self::running();
            $error   = $error['error'];
        }
        if ($error) {
            $parts[] = (string) $error;
        }
        return $retry;
    }

    /**
     * Drop the notice arguments from the address after showing them.
     *
     * @param string[] $args Query arguments.
     * @return string[]
     */
    public static function removable_query_args($args) {
        return array_merge($args, self::COUNTS, array('sps_wm_failed_ids'));
    }

    /**
     * Settings panel: the watermark in use, or why none can be added.
     *
     * @param string $key   Setting key.
     * @param array  $field Schema entry.
     */
    public static function panel_status($key, $field) {
        if (self::KEY !== $key) {
            return;
        }
        if (!self::can_mark()) {
            printf('<div class="sps-panel-note sps-panel-note--warning"><p>%s</p></div>', esc_html__('This server has no image library that can add watermarks (GD or Imagick).', 'seoprostack'));
            return;
        }
        $mark = self::mark();
        if (is_wp_error($mark)) {
            printf('<div class="sps-panel-note sps-panel-note--warning"><p>%s</p></div>', esc_html($mark->get_error_message()));
            // Watermarks can still be removed.
            self::panel_batch();
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one count on the settings screen.
        $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META));
        printf(
            '<div class="sps-panel-note sps-watermark-note">%1$s<p>%2$s %3$s</p></div>',
            wp_get_attachment_image($mark['id'], 'thumbnail', false, array('class' => 'sps-watermark-note__mark', 'alt' => '')),
            esc_html(sprintf(
                /* translators: %d: number of pictures */
                _n('%d picture has a watermark.', '%d pictures have a watermark.', $count, 'seoprostack'),
                $count
            )),
            wp_kses(
                sprintf(
                    /* translators: %s: Media Library address */
                    __('To mark, mark again or unmark some pictures, select them in <a href="%s">Media → Library</a> (list view) and choose a bulk action; what does not fit in 20 seconds carries on in the background.', 'seoprostack'),
                    esc_url(admin_url('upload.php?mode=list'))
                ),
                array('a' => array('href' => array()))
            )
        );
        self::panel_batch();
    }

    /**
     * Add, change or remove watermarks on existing pictures.
     *
     * ## OPTIONS
     *
     * [--remove]
     * : Remove watermarks, putting the kept originals back.
     *
     * [--marked-only]
     * : Mark again only pictures with a watermark record and a kept original. Ignored with --remove.
     *
     * [--stale]
     * : Only re-mark pictures made with a different mark or settings (including legacy records).
     *
     * [--from-start]
     * : Ignore the saved --marked-only/--stale cursor and start at the newest picture.
     *
     * [--dry-run]
     * : List candidates without downloads or writes; animation checks wait for the real run.
     *
     * [--minutes=<n>]
     * : Stop between pictures after this many minutes, keeping the place for the next run. With --marked-only or --stale. Use it instead of a host's timeout, which can stop a picture half done.
     *
     * ## EXAMPLES
     *
     *     wp seoprostack watermark-images --dry-run
     *     wp seoprostack watermark-images
     *     wp seoprostack watermark-images --marked-only --dry-run
     *     wp seoprostack watermark-images --marked-only
     *     wp seoprostack watermark-images --stale --minutes=50
     *     wp seoprostack watermark-images --remove
     *
     * Pictures already marked are marked again from their kept originals,
     * with the current settings. A picture that waited too long for a media
     * batch does not hold the place: it is tried again at the end of the
     * run, and --marked-only and --stale runs keep it in the cursor and try
     * it first next time.
     *
     * @param array $args  Positional arguments.
     * @param array $assoc Options.
     */
    public static function cli($args, $assoc) {
        $opts = self::cli_parse_options($assoc);
        if (!$opts) {
            return;
        }
        $counts = array('added' => 0, 'removed' => 0, 'skipped' => 0, 'failed' => 0);
        $failed = array();
        $busy   = array(); // Waited too long for a media batch this run: tried again at the end.
        $again  = array(); // Kept from an earlier run and failed again: tried first next run.

        list($last, $retry, $scope) = self::cli_load_cursor($opts, $assoc);
        $keep     = $opts['marked_only'] && !$opts['dry'];
        $next     = $last;
        $pinned   = false;
        $deadline = $opts['minutes'] ? microtime(true) + 60 * $opts['minutes'] : 0;

        // First the pictures an earlier run left waiting for a media batch.
        $paused = self::cli_run_list($retry, $opts, $deadline, $counts, $failed, $busy, $again);
        if (!$paused) {
            $paused = self::cli_scan_library($opts, $scope, $keep, $deadline, $last, $next, $pinned, $counts, $failed, $busy, $again);
        }
        // A media batch's lease lasts minutes at most: give pictures that
        // waited for one a second turn instead of leaving them stale.
        if (!$paused && $busy) {
            $waiting = $busy;
            $busy    = array();
            $paused  = self::cli_run_list($waiting, $opts, $deadline, $counts, $failed, $busy, $again, true);
        }
        self::cli_finish($opts, $scope, $keep, $next, $pinned, $paused, $counts, $failed, $busy, $again);
    }

    /**
     * Validate WP-CLI flags and resolve mark signature.
     *
     * @param array $assoc CLI options.
     * @return array|null
     */
    private static function cli_parse_options(array $assoc) {
        $remove      = !empty($assoc['remove']);
        $stale       = !$remove && !empty($assoc['stale']);
        $marked_only = !$remove && (!empty($assoc['marked-only']) || $stale);
        $dry         = !empty($assoc['dry-run']);
        $minutes     = isset($assoc['minutes']) ? max(1, (int) $assoc['minutes']) : 0;
        if ($minutes && !$marked_only) {
            WP_CLI::error('--minutes works with --marked-only or --stale, which keep their place between runs.');
            return null;
        }
        if (!$remove && !self::enabled()) {
            WP_CLI::error('Watermark pictures is off, or waiting for Easy Watermark to be deactivated.');
        }
        $signature = $remove ? '' : self::cli_mark_signature($dry);
        if (null === $signature) {
            return null;
        }
        return array('remove' => $remove, 'stale' => $stale, 'marked_only' => $marked_only, 'dry' => $dry, 'minutes' => $minutes, 'signature' => $signature);
    }

    /**
     * Resolve the active mark's signature for WP-CLI, reporting errors.
     *
     * @param bool $dry Whether running in --dry-run mode.
     * @return string|null
     */
    private static function cli_mark_signature($dry) {
        $mark = self::mark(!$dry);
        if (is_wp_error($mark)) {
            if ($dry && 'watermark_missing' === $mark->get_error_code()) {
                // A dry run changes nothing, so it cannot fetch the mark back from cloud storage.
                WP_CLI::error('The watermark picture’s file is in cloud storage, so a dry run cannot compare pictures with it. A real run fetches it first.');
                return null;
            }
            WP_CLI::error($mark->get_error_message());
            return null;
        }
        $signature = self::mark_signature($mark);
        if (is_wp_error($signature)) {
            WP_CLI::error($signature->get_error_message());
            return null;
        }
        return $signature;
    }

    /**
     * Load the saved --marked-only/--stale cursor when applicable.
     *
     * @param array $opts  Parsed CLI options.
     * @param array $assoc Raw CLI options.
     * @return array{0:int,1:int[],2:string}
     */
    private static function cli_load_cursor(array $opts, array $assoc) {
        $last   = $opts['marked_only'] ? PHP_INT_MAX : 0;
        $retry  = array();
        $scope  = ($opts['stale'] ? 'stale:' : 'marked:') . $opts['signature'];
        $cursor = get_option(self::CURSOR, array());
        if ($opts['marked_only'] && empty($assoc['from-start']) && is_array($cursor) && ($cursor['scope'] ?? '') === $scope) {
            $last  = max(0, (int) ($cursor['before'] ?? PHP_INT_MAX));
            $retry = array_slice(array_map('intval', (array) ($cursor['retry'] ?? array())), 0, self::FAILED_LIMIT);
        }
        return array($last, $retry, $scope);
    }

    /**
     * Process an explicit list of attachment IDs within the time deadline.
     *
     * @param int[] $ids         Attachment IDs to process.
     * @param array $opts        Parsed CLI options.
     * @param float $deadline    Microtime deadline (0 for none).
     * @param array $counts      Totals (by reference).
     * @param array $failed      Failed IDs (by reference).
     * @param array $busy        Busy IDs (by reference).
     * @param array $again       IDs to retry next run (by reference).
     * @param bool  $keep_on_end Append remaining IDs to $busy instead of $again on timeout.
     * @return bool True if paused at the deadline.
     */
    private static function cli_run_list(array $ids, array $opts, $deadline, array &$counts, array &$failed, array &$busy, array &$again, $keep_on_end = false) {
        foreach ($ids as $i => $id) {
            if ($deadline && microtime(true) >= $deadline) {
                if ($keep_on_end) {
                    $busy = array_merge($busy, array_slice($ids, $i));
                } else {
                    $again = array_merge($again, array_slice($ids, $i));
                }
                return true;
            }
            if ('failed' === self::cli_picture($id, $opts, $counts, $failed, $busy)) {
                $again[] = $id;
            }
        }
        return false;
    }

    /**
     * Fetch the next batch of attachment IDs for the CLI scan.
     *
     * @param bool $marked_only Descending marked-attachment cursor mode.
     * @param int  $last        Cursor attachment ID.
     * @return array
     */
    private static function cli_next_ids($marked_only, $last) {
        global $wpdb;
        if ($marked_only) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- indexed descending ID cursor, never an offset or meta-value sort.
            return $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.ID < %d AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s) ORDER BY p.ID DESC LIMIT 100",
                $last,
                self::META
            ));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- paged by ID, so pictures that change are not skipped or repeated.
        return $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND ID > %d ORDER BY ID LIMIT 100",
            $wpdb->esc_like('image/') . '%',
            $last
        ));
    }

    /**
     * Scan through the Media Library in batches until complete or paused.
     *
     * @param array  $opts     Parsed CLI options.
     * @param string $scope    Cursor scope.
     * @param bool   $keep     Whether to persist cursor progress.
     * @param float  $deadline Microtime deadline (0 for none).
     * @param int    $last     Last scanned ID (by reference).
     * @param int    $next     Next cursor ID (by reference).
     * @param bool   $pinned   Whether cursor is pinned on a failure (by reference).
     * @param array  $counts   Totals (by reference).
     * @param array  $failed   Failed IDs (by reference).
     * @param array  $busy     Busy IDs (by reference).
     * @param array  $again    IDs to retry next run (by reference).
     * @return bool True if paused at the deadline.
     */
    private static function cli_scan_library(array $opts, $scope, $keep, $deadline, &$last, &$next, &$pinned, array &$counts, array &$failed, array &$busy, array &$again) {
        while (true) {
            $ids = self::cli_next_ids($opts['marked_only'], $last);
            if (!$ids) {
                if (!$pinned) {
                    $next = 0; // Scan done: only kept pictures are left.
                }
                return false;
            }
            foreach ($ids as $id) {
                $last = (int) $id;
                if ($keep && !$pinned) {
                    // Save before work: a killed run retries this picture, and
                    // a failure pins the cursor here rather than skipping it.
                    $next = $last + 1;
                    self::save_cursor($scope, $next, array_merge($again, $busy));
                }
                // Stop between pictures, never during one, so no lease or
                // half-marked picture is left behind.
                if ($deadline && microtime(true) >= $deadline) {
                    return true;
                }
                if ('failed' === self::cli_picture($last, $opts, $counts, $failed, $busy)) {
                    $pinned = true;
                }
            }
            wp_cache_flush_runtime();
        }
    }

    /**
     * Save final CLI cursor state and print summary output.
     *
     * @param array  $opts   Parsed CLI options.
     * @param string $scope  Cursor scope.
     * @param bool   $keep   Whether to persist cursor progress.
     * @param int    $next   Next cursor ID.
     * @param bool   $pinned Whether cursor is pinned on a failure.
     * @param bool   $paused Whether stopped at the time budget.
     * @param array  $counts Totals.
     * @param array  $failed Failed IDs.
     * @param array  $busy   Busy IDs.
     * @param array  $again  IDs to retry next run.
     */
    private static function cli_finish(array $opts, $scope, $keep, $next, $pinned, $paused, array $counts, array $failed, array $busy, array $again) {
        if ($opts['dry']) {
            if ($paused) {
                WP_CLI::log('Paused at the time budget.');
            }
            WP_CLI::success(sprintf($opts['remove'] ? '%d pictures would be unmarked.' : '%d pictures would be marked.', $opts['remove'] ? $counts['removed'] : $counts['added']));
            return;
        }
        $kept = array_values(array_unique(array_merge($again, $busy)));
        if ($keep) {
            if ($pinned || $paused || $kept) {
                self::save_cursor($scope, $next, $kept);
            } else {
                delete_option(self::CURSOR);
            }
        }
        // Pictures still waiting for a media batch count as failed.
        foreach ($busy as $id) {
            $counts['failed']++;
            if (count($failed) < self::FAILED_LIMIT) {
                $failed[] = $id;
            }
        }
        if ($paused) {
            WP_CLI::log('Paused at the time budget; run the same command again to carry on.');
        }
        WP_CLI::success(sprintf('%d marked, %d unmarked, %d left alone, %d failed.', $counts['added'], $counts['removed'], $counts['skipped'], $counts['failed']));
        if ($failed) {
            WP_CLI::log(self::failed_text(array('sps_wm_failed' => $counts['failed'], 'sps_wm_failed_ids' => $failed)));
        }
        if ($keep && $kept) {
            WP_CLI::log(sprintf('%d pictures are kept in the cursor and tried first next run.', count($kept)));
        }
    }

    /**
     * Save the --marked-only/--stale place: where the scan carries on, and
     * the pictures to try first.
     *
     * @param string $scope  Scope and mark signature.
     * @param int    $before Next run looks at pictures below this ID.
     * @param array  $retry  Attachment IDs to try first.
     */
    private static function save_cursor($scope, $before, array $retry) {
        $cursor = array('scope' => $scope, 'before' => (int) $before);
        if ($retry) {
            $cursor['retry'] = array_slice(array_values(array_unique(array_map('intval', $retry))), 0, self::FAILED_LIMIT);
        }
        update_option(self::CURSOR, $cursor, false);
    }

    /**
     * Mark, mark again or unmark one picture for watermark-images.
     *
     * @param int   $id     Attachment ID.
     * @param array $opts   remove, stale, marked_only, dry and signature.
     * @param array $counts Totals, by reference.
     * @param array $failed Failed IDs (at most FAILED_LIMIT), by reference.
     * @param array $busy   IDs that waited too long for a media batch, by reference.
     * @return string "failed", "busy" or "done" (including skipped).
     */
    private static function cli_picture($id, array $opts, array &$counts, array &$failed, array &$busy) {
        $id = (int) $id;
        if (!self::cli_should_process($id, $opts, $counts)) {
            return 'done';
        }
        if ($opts['dry']) {
            self::cli_dry_run_picture($id, $opts, $counts);
            return 'done';
        }
        $status = $opts['remove'] ? self::remove($id) : self::add($id);
        if (!is_wp_error($status)) {
            $counts[isset($counts[$status]) ? $status : 'skipped']++;
            return 'done';
        }
        if (!$opts['remove'] && self::unmarkable($id)) {
            $counts['skipped']++;
            return 'done';
        }
        WP_CLI::warning(sprintf('%d: %s', $id, $status->get_error_message()));
        if ('watermark_busy' === $status->get_error_code() && count($busy) < self::FAILED_LIMIT) {
            // Another batch holds the lease (or a killed run left it, for up
            // to five minutes): try again later rather than pin the cursor.
            $busy[] = $id;
            return 'busy';
        }
        $counts['failed']++;
        if (count($failed) < self::FAILED_LIMIT) {
            $failed[] = $id;
        }
        return 'failed';
    }

    /**
     * Decide whether a picture qualifies for this CLI run.
     *
     * @param int   $id     Attachment ID.
     * @param array $opts   Parsed CLI options.
     * @param array $counts Totals (by reference).
     * @return bool
     */
    private static function cli_should_process($id, array $opts, array &$counts) {
        if ($opts['marked_only']) {
            $record = self::record($id);
            if (!$record) {
                return false;
            }
            if ('' === $record['backup']) {
                $counts['skipped']++;
                return false;
            }
            if ($opts['stale'] && ($record['signature'] ?? '') === $opts['signature']) {
                return false;
            }
        }
        return $opts['remove'] ? (bool) self::record($id) : !(bool) self::unmarkable($id, false);
    }

    /**
     * Log and count one candidate picture in --dry-run mode.
     *
     * @param int   $id     Attachment ID.
     * @param array $opts   Parsed CLI options.
     * @param array $counts Totals (by reference).
     */
    private static function cli_dry_run_picture($id, array $opts, array &$counts) {
        $meta = wp_get_attachment_metadata($id);
        if (!$opts['remove'] && is_array($meta) && isset($meta['width'], $meta['height']) && min((int) $meta['width'], (int) $meta['height']) < (int) SEOProStack_Settings::get('watermark_images_min')) {
            return;
        }
        WP_CLI::log(sprintf('%d %s', $id, get_attached_file($id)));
        $counts[$opts['remove'] ? 'removed' : 'added']++;
    }

    /* --------------------------------------------------------------------- */
    /* File checks                                                            */
    /* --------------------------------------------------------------------- */

    /**
     * Whether a picture is animated (GIF, WebP or PNG); marking would keep
     * only the first frame.
     *
     * @param string $path File path.
     * @param string $mime MIME type.
     * @return bool
     */
    private static function is_animated($path, $mime) {
        if ('image/gif' === $mime) {
            $data = (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
            return preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $data) > 1;
        }
        if ('image/webp' !== $mime && 'image/png' !== $mime) {
            return false;
        }
        $head = (string) file_get_contents($path, false, null, 0, 'image/png' === $mime ? 4096 : 32); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        if ('image/webp' === $mime) {
            return strlen($head) > 20 && 'VP8X' === substr($head, 12, 4) && (ord($head[20]) & 0x02);
        }
        $control = strpos($head, 'acTL');
        $data    = strpos($head, 'IDAT');
        return false !== $control && (false === $data || $control < $data);
    }
}
