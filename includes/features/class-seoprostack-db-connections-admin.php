<?php
/**
 * Database connections: Server panel note and Site Health check.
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

final class SEOProStack_Db_Connections_Admin {

    /** Site Health test ID. */
    const TEST = 'seoprostack-db-connections';

    /**
     * Render status summary inside the Server → Database connections Options panel.
     *
     * @param string $key Setting key.
     */
    public static function panel($key) {
        if (SEOProStack_Db_Connections::KEY !== $key || !SEOProStack_Settings::can_change()) {
            return;
        }
        $disk  = SEOProStack_Db_Dropin::inspect(SEOProStack_Db_Connections::config());
        $stats = SEOProStack_Db_Stats::read();
        $info  = SEOProStack_Db_Connections::runtime_info();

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
        if (!SEOProStack_Db_Connections::enabled()) {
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
        $disk = SEOProStack_Db_Dropin::inspect(SEOProStack_Db_Connections::config());
        $info = SEOProStack_Db_Connections::runtime_info();
        $meta = self::health_meta($disk['state']);

        return array(
            'label'       => $meta['label'],
            'status'      => $meta['status'],
            'badge'       => array('label' => __('Performance', 'seoprostack'), 'color' => $meta['color']),
            'description' => '<p>' . esc_html(self::status_summary($disk, $info)) . '</p>',
            'actions'     => '',
            'test'        => self::TEST,
        );
    }

    /**
     * Site Health status metadata per drop-in disk state.
     *
     * @param string $state State from inspect().
     * @return array{label:string,status:string,color:string}
     */
    private static function health_meta($state) {
        $map = array(
            'broken_symlink' => array('label' => __('Database connections drop-in could not be installed', 'seoprostack'), 'status' => 'recommended', 'color' => 'orange'),
            'unwritable'     => array('label' => __('Database connections drop-in could not be installed', 'seoprostack'), 'status' => 'recommended', 'color' => 'orange'),
            'foreign'        => array('label' => __('Another database drop-in (wp-content/db.php) is active', 'seoprostack'), 'status' => 'good', 'color' => 'blue'),
            'symlink'        => array('label' => __('Another database drop-in (wp-content/db.php) is active', 'seoprostack'), 'status' => 'good', 'color' => 'blue'),
            'missing'        => array('label' => __('Database connections drop-in needs syncing', 'seoprostack'), 'status' => 'recommended', 'color' => 'orange'),
            'outdated'       => array('label' => __('Database connections drop-in needs syncing', 'seoprostack'), 'status' => 'recommended', 'color' => 'orange'),
        );
        if (isset($map[$state])) {
            return $map[$state];
        }
        return array('label' => __('Database connection pacing and retry are active', 'seoprostack'), 'status' => 'good', 'color' => 'blue');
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
        $fixed = array(
            'foreign'    => __('Another plugin or host already provides wp-content/db.php; SEO Pro Stack leaves it untouched.', 'seoprostack'),
            'symlink'    => __('Another plugin or host already provides wp-content/db.php; SEO Pro Stack leaves it untouched.', 'seoprostack'),
            'unwritable' => __('wp-content is not writable, so wp-content/db.php could not be installed.', 'seoprostack'),
        );
        if (isset($fixed[$disk['state']])) {
            return $fixed[$disk['state']];
        }
        if (!SEOProStack_Db_Connections::enabled()) {
            return __('Switched off; wp-content/db.php is not installed.', 'seoprostack');
        }
        return self::active_summary($disk['state'], $info);
    }

    /**
     * Status message when the feature is switched on and not blocked.
     *
     * @param string $state Disk state.
     * @param array  $info  Runtime info.
     * @return string
     */
    private static function active_summary($state, array $info) {
        if ('active' === $state && $info['active']) {
            /* translators: 1: connection mode, 2: rate limit per second */
            return sprintf(__('Active via wp-content/db.php (%1$s; account pace limit %2$d new connections/s).', 'seoprostack'), self::connection_mode_label($info), (int) $info['rate_limit']);
        }
        if ('active' === $state) {
            return __('wp-content/db.php is installed and will take effect on the next request.', 'seoprostack');
        }
        return __('wp-content/db.php will be synced on the next admin save, cron run or WP-CLI sync.', 'seoprostack');
    }

    /**
     * Label describing the active connection mode for the current request.
     *
     * @param array $info Runtime info.
     * @return string
     */
    private static function connection_mode_label(array $info) {
        if (!$info['persistent_used']) {
            return __('non-persistent connection', 'seoprostack');
        }
        return $info['reused'] ? __('persistent connection reused', 'seoprostack') : __('persistent connection opened', 'seoprostack');
    }
}
