<?php
/**
 * Database connections: `wp seoprostack db-connections`.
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

final class SEOProStack_Db_Connections_Cli {

    /**
     * Shows, syncs, removes or resets stats for the Database connections drop-in.
     *
     * ## OPTIONS
     *
     * [<command>]
     * : status (default), sync, remove or reset-stats.
     *
     * @param array $args Positional arguments.
     */
    public static function run($args) {
        $command = isset($args[0]) ? (string) $args[0] : 'status';
        $map     = array(
            'status'      => 'status',
            'sync'        => 'sync',
            'remove'      => 'remove',
            'reset-stats' => 'reset_stats',
        );
        if (!isset($map[$command])) {
            WP_CLI::error('Usage: wp seoprostack db-connections [status|sync|remove|reset-stats]');
            return;
        }
        call_user_func(array(__CLASS__, $map[$command]));
    }

    /** Sync wp-content/db.php. */
    private static function sync() {
        $res = SEOProStack_Db_Connections::sync();
        if ($res['ok']) {
            WP_CLI::success(sprintf('wp-content/db.php: %s (state=%s).', $res['action'], $res['state']));
            return;
        }
        WP_CLI::warning(sprintf('wp-content/db.php: %s (state=%s) %s', $res['action'], $res['state'], $res['note']));
    }

    /** Remove our managed wp-content/db.php drop-in. */
    private static function remove() {
        $info = SEOProStack_Db_Dropin::inspect();
        if (in_array($info['state'], array('foreign', 'symlink', 'broken_symlink'), true)) {
            WP_CLI::warning($info['note']);
            return;
        }
        if (SEOProStack_Db_Dropin::remove()) {
            WP_CLI::success('Removed SEO Pro Stack wp-content/db.php drop-in (if present).');
            return;
        }
        WP_CLI::error('Could not remove wp-content/db.php.');
    }

    /** Reset per-UID pacing and retry statistics. */
    private static function reset_stats() {
        if (SEOProStack_Db_Pacer::reset_stats()) {
            WP_CLI::success('Reset per-UID database connection pacing stats.');
            return;
        }
        WP_CLI::error('Could not reset pacing stats.');
    }

    /** Print drop-in state and account-wide pacing statistics. */
    private static function status() {
        $config = SEOProStack_Db_Connections::config();
        $disk   = SEOProStack_Db_Dropin::inspect($config);
        $info   = SEOProStack_Db_Connections::runtime_info();
        $stats  = SEOProStack_Db_Pacer::read_stats();

        $rows = array(
            array('field' => 'enabled', 'value' => SEOProStack_Db_Connections::enabled() ? 'yes' : 'no'),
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
}
