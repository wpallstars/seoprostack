<?php
/**
 * `wp seoprostack keep-cached`: fill the page cache now (see
 * SEOProStack_Keep_Pages_Cached).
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

final class SEOProStack_Keep_Cached_CLI {

    /**
     * Register the command.
     */
    public static function register() {
        WP_CLI::add_command('seoprostack keep-cached', array(__CLASS__, 'run'), array(
            'shortdesc' => 'Fill the page cache now: open the pages Keep pages cached would, and show how each answered.',
            'synopsis'  => array(
                array(
                    'type'        => 'flag',
                    'name'        => 'status',
                    'optional'    => true,
                    'description' => 'Show this site’s last warming results without opening any pages.',
                ),
                array(
                    'type'        => 'flag',
                    'name'        => 'queue',
                    'optional'    => true,
                    'description' => 'Schedule a complete background fill with the normal hosting limits.',
                ),
                array(
                    'type'        => 'flag',
                    'name'        => 'network',
                    'optional'    => true,
                    'description' => 'Every site of the network.',
                ),
                array(
                    'type'        => 'flag',
                    'name'        => 'dry-run',
                    'optional'    => true,
                    'description' => 'List the pages without opening them (only the home page is opened, to read its links).',
                ),
            ),
        ));
    }

    /**
     * `wp seoprostack keep-cached [--network] [--dry-run]`: open the pages
     * now, one at a time, and show each answer.
     *
     * @param array $args  Positional arguments (none).
     * @param array $assoc Flags.
     */
    public static function run($args, $assoc) {
        unset($args);
        if (!empty($assoc['status'])) {
            WP_CLI::log(SEOProStack_Keep_Pages_Cached::status());
            return;
        }
        $network = !empty($assoc['network']) && is_multisite();
        if (!empty($assoc['queue']) && empty($assoc['dry-run'])) {
            if (!SEOProStack_Keep_Pages_Cached::enabled() || !SEOProStack_Keep_Pages_Cached::page_cache()) {
                WP_CLI::error('Automatic warming is inactive.');
            }
            SEOProStack_Keep_Cached_Queue::fill_later($network);
            WP_CLI::success('Background fill scheduled.');
            return;
        }
        if ('comprehensive' === SEOProStack_Settings::get(SEOProStack_Keep_Pages_Cached::DEPTH)) {
            WP_CLI::log('Priority pages only. Use --queue to include the sitemap in bounded background batches.');
        }
        $blogs = array();
        $urls  = SEOProStack_Keep_Cached_Pages::to_open($network, $blogs);
        if (!empty($assoc['dry-run'])) {
            WP_CLI::log(implode("\n", $urls));
            WP_CLI::success(sprintf('%d pages.', count($urls)));
            return;
        }
        self::fill($urls, $blogs, $network);
    }

    /** Immediate, interactive fill; each network URL uses its own site's route. */
    private static function fill(array $urls, array $blogs, $network) {
        if ('litespeed' === SEOProStack_Keep_Cached_Requests::page_cache() && !SEOProStack_Litespeed::deliver_purge()) {
            WP_CLI::warning('LiteSpeed Cache still holds a purge the server did not take: pages may answer from the cache as before it.');
        }
        $mobile  = SEOProStack_Keep_Cached_Requests::mobile_copy();
        $stats   = array();
        $count   = 0;
        $stopped = false;
        foreach ($urls as $url) {
            $answers = array();
            $opened  = SEOProStack_Keep_Cached_Requests::open($url, $mobile, $blogs[$url] ?? 0);
            foreach ($opened as $answer) {
                $code = is_int($answer['code']) ? $answer['code'] : SEOProStack_Keep_Cached_Requests::reason($answer['code']);
                $answers[] = trim($code . ' ' . $answer['cache']);
            }
            WP_CLI::log($url . ' ' . implode(' | ', $answers));
            if (SEOProStack_Keep_Cached_Requests::count_answers($opened, $stats)) {
                ++$count;
            } elseif (SEOProStack_Keep_Cached_Requests::refused($opened)) {
                $stopped = true;
                break;
            }
        }
        SEOProStack_Keep_Cached_Queue::record($stats, $count, $stopped);
        if (!empty($stats['failed'])) {
            WP_CLI::error(sprintf('%d pages opened, %d failed. Last failure: %s. Use --queue for background retries.', $count, $stats['failed'], $stats['failure']));
        }
        self::start_crawler($network);
        WP_CLI::success(sprintf('%d pages opened.', $count));
    }

    /** A manual network fill must not start just one site's crawler. */
    private static function start_crawler($network) {
        if (!$network && SEOProStack_Keep_Cached_Requests::litespeed_crawler() && class_exists('SEOProStack_Litespeed_Crawler')) {
            if (SEOProStack_Litespeed_Crawler::start()) {
                WP_CLI::log('LiteSpeed Cache crawler started.');
            } else {
                WP_CLI::warning('LiteSpeed Cache crawler not started: LiteSpeed Cache is not loaded in this run.');
            }
        }
    }
}
