<?php
/**
 * Keep pages cached: the pages waiting to be opened, and the WP-Cron batch
 * that opens them (see SEOProStack_Keep_Pages_Cached).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Marcus Quinn
 * Additional terms (GPL-3.0 section 7(b)): SEOPROSTACK-ATTRIBUTION.txt
 * Provenance: wpas-5149fc42f5cbc37c. Copies, even of part, keep these lines.
 *
 * @package SEOProStack
 * @since 1.3.145
 */

if (!defined('ABSPATH')) {
    exit;
}

final class SEOProStack_Keep_Cached_Queue {

    /** WP-Cron hook for each batch. */
    const HOOK = 'seoprostack_keep_pages_cached';

    /** Pages waiting to be opened, and what to work out first. Not autoloaded. */
    const OPTION = 'seoprostack_keep_pages_cached_queue';

    /** When the last fill finished and how many pages it opened. Not autoloaded. */
    const LAST = 'seoprostack_keep_pages_cached_last';

    /** Seconds after a purge: LiteSpeed applies it when the purging request ends. */
    const DELAY = 90;

    /** Most seconds purges one after another move the fill back. */
    const WAIT = 600;

    /** Seconds between batches. */
    const GAP = 60;

    /** WP-Optimize's WP-Cron hook that preloads its page cache. */
    const WPO_PRELOAD = 'wpo_page_cache_run_preload';

    /**
     * Batches in a row the server may refuse (or a purge may still wait)
     * before the rest is left to LiteSpeed Cache's crawler. Each waits a
     * GAP longer than the one before.
     */
    const STOPS = 5;

    /**
     * Batches that may open pages at once on one hosting account (filter
     * seoprostack_keep_cached_slots; below 1, no limit). Every install that
     * runs as the same system user shares them. On one shared account (6
     * cores) with 24 networks, a fleet-wide update purged each network in
     * turn and all of them refilled at once, each page a full build in a
     * web PHP worker, until the host's CPU protection refused every site
     * of the account, unrelated ones too (#1471).
     */
    const SLOTS = 2;

    /** The slot this batch holds: an open file it has locked, or null. */
    private static $slot = null;

    /**
     * Pages waiting, with defaults.
     *
     * @return array urls, blogs (address => site ID), added (address => when a
     *               saved post queued it), full (work out the pages first), network
     *               (for every site), site (the next network site), crawl (start
     *               LiteSpeed Cache's crawler after), preload (start WP-Optimize's
     *               preload after), since (first purge not yet worked out), purges
     *               (count), opened (count), stops (batches stopped in a row), round
     *               (a network fill's round: 1, every site's first pages; 2, the rest
     *               of each site's main pages).
     */
    public static function get() {
        self::forget();
        $queue = get_option(self::OPTION, array());
        $queue = (is_array($queue) ? $queue : array()) + array('urls' => array(), 'blogs' => array(), 'added' => array(), 'site' => 0, 'round' => 1, 'since' => 0, 'purges' => 0, 'opened' => 0, 'stops' => 0);
        return array(
            'urls'    => array_values(array_filter((array) $queue['urls'], 'is_string')),
            'blogs'   => array_map('intval', (array) $queue['blogs']),
            'added'   => array_map('intval', (array) $queue['added']),
            'full'    => !empty($queue['full']),
            'network' => !empty($queue['network']),
            'site'    => (int) $queue['site'],
            'round'   => 2 === (int) $queue['round'] ? 2 : 1,
            'crawl'   => !empty($queue['crawl']),
            'preload' => !empty($queue['preload']),
            'since'   => (int) $queue['since'],
            'purges'  => (int) $queue['purges'],
            'opened'  => (int) $queue['opened'],
            'stops'   => (int) $queue['stops'],
            'stats'   => (array) ($queue['stats'] ?? array()),
            'map'     => (array) ($queue['map'] ?? array()),
        );
    }

    /**
     * Forget this request's copy of the queue, so the next read gets the
     * stored one, and update_option() compares with it. A purge or a saved
     * post in another request can change the queue while a batch runs (up
     * to a minute and a half from the command line); with the copy the
     * batch read itself, done() deleted the new fill or wrote the old queue
     * back over it, and the site stayed unfilled (#1240).
     */
    private static function forget() {
        wp_cache_delete(self::OPTION, 'options');
        // Delete the whole list of options known to be missing, rather than
        // reading, changing and writing back this request's copy of it,
        // which could overwrite another request's change to the list.
        // WordPress rebuilds it as options are read.
        wp_cache_delete('notoptions', 'options');
    }

    /**
     * Fill the whole cache again a little later.
     *
     * @param bool $network Every site of the network.
     * @param bool $preload Start WP-Optimize's preload when the fill ends.
     */
    public static function fill_later($network, $preload = false) {
        $queue            = self::get();
        $queue['full']    = true;
        $queue['map']     = array();
        // A new purge or a repaired origin needs a fresh retry budget.
        $queue['stops']   = 0;
        $queue['network'] = $queue['network'] || $network;
        $queue['preload'] = $queue['preload'] || $preload;
        if ($network) {
            $queue['site']  = 0;
            $queue['round'] = 1;
        }
        $queue['since']   = $queue['since'] ? $queue['since'] : time();
        ++$queue['purges'];
        // Purges one after another (a run of updates) move the fill back
        // until they stop, for up to WAIT seconds after the first.
        self::save($queue, self::DELAY, time() - $queue['since'] < self::WAIT);
    }

    /**
     * Open these pages again a little later.
     *
     * @param string[] $urls  Addresses (already cleaned).
     * @param int      $delay Seconds before the batch.
     */
    public static function add(array $urls, $delay) {
        $queue         = self::get();
        $queue['urls'] = self::merge($queue['urls'], $urls);
        foreach ($urls as $url) {
            $queue['added'][$url] = time();
        }
        self::save($queue, $delay, false);
    }

    /**
     * Store what waits and make sure a batch is scheduled.
     *
     * @param array $queue From get().
     * @param int   $delay Seconds before the batch.
     * @param bool  $later Move a batch due sooner to $delay, so it runs after this purge reached the cache.
     */
    private static function save(array $queue, $delay, $later) {
        $queue['urls']  = array_slice($queue['urls'], 0, SEOProStack_Keep_Cached_Pages::MAX);
        $queue['blogs'] = array_intersect_key($queue['blogs'], array_flip($queue['urls']));
        $queue['added'] = array_intersect_key($queue['added'], array_flip($queue['urls']));
        update_option(self::OPTION, $queue, false);
        $next = wp_next_scheduled(self::HOOK);
        if ($next && $later && $next < time() + $delay) {
            wp_clear_scheduled_hook(self::HOOK);
            $next = false;
        }
        if (!$next) {
            wp_schedule_single_event(time() + $delay, self::HOOK);
        }
    }

    /**
     * Work out the pages to open, and keep them with any already waiting.
     * A purge since then leaves the queue marked to work them out again.
     *
     * @param array $queue From get(), marked full.
     * @return array The queue as stored now.
     */
    public static function plan(array $queue, $start, $budget) {
        $planned = SEOProStack_Keep_Cached_Pages::plan_network($queue['network'], $queue['site'], $start, $budget, count($queue['urls']), $queue['round']);
        $latest          = self::get();
        $latest['urls']  = array_slice(self::merge($latest['urls'], $planned['urls']), 0, SEOProStack_Keep_Cached_Pages::MAX);
        $latest['blogs'] = array_intersect_key($latest['blogs'] + $planned['blogs'], array_flip($latest['urls']));
        $latest['crawl'] = $latest['crawl'] || SEOProStack_Keep_Cached_Requests::litespeed_crawler();
        if ($latest['purges'] === $queue['purges']) {
            $latest = array_merge($latest, array('full' => !$planned['done'], 'network' => !$planned['done'], 'site' => $planned['site'], 'round' => $planned['round'], 'since' => $planned['done'] ? 0 : $latest['since']));
            if ($planned['done'] && 'comprehensive' === SEOProStack_Settings::get(SEOProStack_Keep_Pages_Cached::DEPTH)) {
                $latest['full'] = true;
                $latest['map']  = array('offset' => 0);
            }
        }
        update_option(self::OPTION, $latest, false);
        return $latest;
    }

    /** A network fill already covers this child's priority pages. */
    public static function sitemap_later() {
        $queue = self::get();
        if (!$queue['full'] || $queue['map']) {
            ++$queue['purges'];
            $queue['full'] = true;
            $queue['map']  = array('offset' => 0);
            self::save($queue, self::DELAY, false);
        }
    }

    /** Read at most one bounded sitemap slice, only when the queue has drained. */
    public static function sitemap(array $queue) {
        require_once SEOPROSTACK_DIR . 'includes/class-seoprostack-keep-cached-sitemap.php';
        $slice  = SEOProStack_Keep_Cached_Sitemap::next($queue['map']);
        $latest = self::get();
        if ($latest['purges'] !== $queue['purges'] || $latest['map'] !== $queue['map']) {
            return $latest;
        }
        if (null === $slice) {
            $latest['error'] = true;
            $latest['stats']['failed']  = 1 + ($latest['stats']['failed'] ?? 0);
            $latest['stats']['failure'] = __('Could not read the site’s XML sitemap', 'seoprostack');
            return $latest;
        }
        $urls = self::merge($latest['urls'], $slice['urls']);
        if (count($urls) <= SEOProStack_Keep_Cached_Pages::MAX) {
            $latest['urls'] = $urls;
            $latest['map']  = $slice['map'];
            $latest['full'] = (bool) $slice['map'];
            update_option(self::OPTION, $latest, false);
        }
        return $latest;
    }

    /**
     * After a batch: take the opened pages off the queue as it is now (a
     * purge or a saved post may have changed it meanwhile), except pages a
     * post saved since the batch began queued again, as the batch may have
     * opened them before the save; then schedule the next batch, or start
     * LiteSpeed Cache's crawler or WP-Optimize's preload for the rest of
     * the site when all are done, so they come after these pages.
     *
     * A batch the server refused, or that waited for a purge to reach the
     * cache, is stopped: the next waits a GAP longer for each such batch in
     * a row that opened nothing, and after STOPS of them the rest is left
     * to LiteSpeed Cache's crawler. A refused page goes to the end, so one
     * page the server always refuses cannot hold up the others.
     *
     * @param string[] $opened  Pages opened.
     * @param int      $began   When the batch began.
     * @param bool     $stopped Stopped early: refused, or a purge still waiting.
     * @param string   $refused The page the server refused, if any.
     */
    public static function done(array $opened, $began, $stopped = false, $refused = '', array $stats = array(), array $skipped = array()) {
        $latest = self::get();
        if (!$stats && $stopped) {
            $stats = $latest['stats'];
            $stats['failed']  = 1 + ($stats['failed'] ?? 0);
            $stats['failure'] = __('Purge pending', 'seoprostack');
        }
        $latest['stats'] = $stats;
        $latest['urls']  = self::remaining($latest, array_merge($opened, $skipped), $began, $refused);
        $latest['blogs']   = array_intersect_key($latest['blogs'], array_flip($latest['urls']));
        $latest['opened'] += count($opened);
        $stops             = 0;
        if ($stopped) {
            $stops = $opened ? 1 : $latest['stops'] + 1;
        }
        $latest['stops'] = $stops;
        $gave_up         = $stops > self::STOPS;
        if (($latest['urls'] || $latest['full']) && !$gave_up) {
            self::save($latest, self::GAP * ($stops ? $stops : 1), false);
            return;
        }
        delete_option(self::OPTION);
        self::record($stats, $latest['opened'], $gave_up);
        self::start_preload($latest, $gave_up);
    }

    /** Retain concurrent saves and move a temporary failure to the back. */
    private static function remaining(array $queue, array $processed, $began, $refused) {
        $again = array_keys(array_filter($queue['added'], static function ($time) use ($began) {
            return $time >= $began;
        }));
        $urls = array_diff($queue['urls'], array_diff($processed, $again));
        if ('' !== $refused && in_array($refused, $urls, true)) {
            $urls   = array_diff($urls, array($refused));
            $urls[] = $refused;
        }
        return array_values($urls);
    }

    /** Hand off to an already configured crawler after our own requests. */
    private static function start_preload(array $latest, $gave_up) {
        $crawl = $latest['crawl'] || ($gave_up && SEOProStack_Keep_Cached_Requests::litespeed_crawler());
        if ($crawl && class_exists('SEOProStack_Litespeed_Crawler')) {
            // Respects the per-UID crawler slot lock; if another install is crawling, LiteSpeed Cache's scheduled turns pick it up later.
            SEOProStack_Litespeed_Crawler::start();
        }
        if ($latest['preload'] && SEOProStack_Keep_Cached_Requests::wp_optimize_preloads() && !wp_next_scheduled(self::WPO_PRELOAD)) {
            // As WP-Optimize's Purge button schedules it.
            wp_schedule_single_event(time() + 10, self::WPO_PRELOAD);
        }
    }

    /** Retain the previous success when an entire fill failed. */
    public static function record(array $stats, $opened, $stopped) {
        $last = get_option(self::LAST, array());
        $stats['success'] = $stats['success'] ?? ($last['success'] ?? 0);
        update_option(self::LAST, array('time' => time(), 'opened' => $opened, 'stopped' => $stopped) + $stats, false);
    }

    /**
     * Take one of the hosting account's slots for this batch, without
     * waiting (SLOTS). A slot is a lock on a file in the system's temporary
     * folder named with the system user's ID, so every install of that
     * user takes from the same slots; under CloudLinux's CageFS that folder
     * is the account's own. The system lets the lock go when the batch's
     * process ends, even if PHP stops mid-batch. Only a slot another batch
     * holds counts as taken: where no slot file can be opened or locked
     * (a file system without locks), batches go on as before.
     *
     * @return bool Whether this batch may open pages.
     */
    public static function take_slot() {
        $slots = (int) apply_filters('seoprostack_keep_cached_slots', self::SLOTS);
        if ($slots < 1 || null !== self::$slot) {
            return true;
        }
        $user = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $dir  = untrailingslashit(sys_get_temp_dir());
        if (!self::may_use($dir)) {
            return true;
        }
        $busy = false;
        for ($i = 1; $i <= $slots; $i++) {
            $file = self::open_slot($dir, $dir . '/seoprostack-fill-' . $user . '-' . $i . '.lock');
            if (!$file) {
                continue;
            }
            $held = 0;
            if (flock($file, LOCK_EX | LOCK_NB, $held)) {
                self::$slot = $file;
                return true;
            }
            $busy = $busy || (bool) $held;
            fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }
        return !$busy;
    }

    /**
     * Open one slot's lock file, created if missing.
     *
     * @param string $dir  Its folder.
     * @param string $path The file.
     * @return resource|false
     */
    private static function open_slot($dir, $path) {
        if (file_exists($path) ? !is_writable($path) : !is_writable($dir)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a lock file, as fopen() below.
            return false;
        }
        return fopen($path, 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a lock between the account's sites.
    }

    /**
     * Whether PHP may open files in this folder: some hosts limit it to the
     * site's own (open_basedir), where checking the folder at all would log
     * a warning with every batch.
     *
     * @param string $dir Folder, without a trailing slash.
     * @return bool
     */
    private static function may_use($dir) {
        $allowed = (string) ini_get('open_basedir');
        if ('' === $allowed) {
            return true;
        }
        foreach (explode(PATH_SEPARATOR, $allowed) as $path) {
            $path = untrailingslashit($path);
            if ('' !== $path && 0 === strpos($dir . '/', $path . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Let this batch's slot go.
     */
    public static function release_slot() {
        if (null === self::$slot) {
            return;
        }
        flock(self::$slot, LOCK_UN);
        fclose(self::$slot); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        self::$slot = null;
    }

    /**
     * No slot was free: try again a GAP later, with the queue as it is now.
     * It does not count as a stop, as the server refused nothing.
     */
    public static function no_slot() {
        $latest = self::get();
        if ($latest['urls'] || $latest['full']) {
            self::save($latest, self::GAP, false);
        }
    }

    /**
     * Nothing left waiting.
     */
    public static function clear() {
        wp_clear_scheduled_hook(self::HOOK);
        delete_option(self::OPTION);
    }

    /**
     * Two lists in order, without repeats.
     *
     * @param string[] $first  Addresses.
     * @param string[] $second Addresses.
     * @return string[]
     */
    private static function merge(array $first, array $second) {
        return array_values(array_unique(array_merge($first, $second)));
    }
}
