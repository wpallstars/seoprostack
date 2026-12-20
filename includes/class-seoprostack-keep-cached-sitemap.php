<?php
/**
 * Keep pages cached: a resumable pass over the site's XML sitemap.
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

final class SEOProStack_Keep_Cached_Sitemap {

    /** Never put an entire directory, or an entire large index, in an option. */
    const PAGES = 200;
    const FILES = 20;
    const BYTES = 8 * MB_IN_BYTES;

    /**
     * One file per batch. An index leads to URL sets, never more indexes.
     * Offset counts source records, including pages excluded from caching.
     *
     * @param array $map Current file, record offset and remaining index slice.
     * @return array|null Pages and continuation, or null to retry this slice.
     */
    public static function next(array $map) {
        $empty = array('urls' => array(), 'map' => array());
        if ('comprehensive' !== SEOProStack_Settings::get(SEOProStack_Keep_Pages_Cached::DEPTH)) {
            return $empty;
        }
        $child = !empty($map['files']);
        $url   = $child ? $map['files'][0] : SEOProStack_Litespeed::sitemap_index();
        if (!$child && '' === $url) {
            // WordPress disables its sitemap on sites hidden from search engines.
            return $empty;
        }
        if (!self::local($url) || !class_exists('XMLReader')) {
            return null;
        }
        $slice = self::read($url, (int) $map['offset']);
        if (!$slice || ($child && $slice['index'])) {
            return null;
        }
        return array(
            'urls' => $slice['index'] ? array() : SEOProStack_Keep_Cached_Pages::clean($slice['urls'], self::PAGES),
            'map'  => self::advance($map, $slice),
        );
    }

    /** Finish this file before resuming the next index slice. */
    private static function advance(array $map, array $slice) {
        if ($slice['index']) {
            $map = array('offset' => 0, 'files' => $slice['urls'], 'resume' => $slice['resume']);
        } elseif ($slice['resume']) {
            $map['offset'] = $slice['resume'];
        } elseif (!empty($map['files'])) {
            array_shift($map['files']);
            $map['offset'] = 0;
        } else {
            $map = array();
        }
        if (isset($map['files']) && !$map['files']) {
            $map = $map['resume'] ? array('offset' => $map['resume']) : array();
        }
        return $map;
    }

    /** Same scheme, authority, port and site path. No credentials, traversal or queries. */
    private static function local($url) {
        return is_string($url) && strlen($url) <= 2048 && 0 === strpos($url, home_url('/'))
            && !preg_match('~[?#\\\\\x00-\x20]|(?:^|/)\.{1,2}(?:/|$)|%(?:2f|5c|2e|25)~i', $url);
    }

    /** Read via the same origin as the warmer, with no redirects or cookies. */
    private static function read($url, $offset) {
        $resolve = SEOProStack_Keep_Cached_Requests::resolver($url);
        if ($resolve) {
            add_action('http_api_curl', $resolve);
        }
        try {
            $response = wp_remote_get($url, array(
                'timeout'             => 10, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout -- one sitemap in a background batch.
                'redirection'         => 0,
                'limit_response_size' => self::BYTES + 1,
                'user-agent'          => SEOProStack_Keep_Cached_Requests::AGENT,
            ));
        } finally {
            if ($resolve) {
                remove_action('http_api_curl', $resolve);
            }
        }
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return null;
        }
        $xml = wp_remote_retrieve_body($response);
        if ('' === $xml || strlen($xml) > self::BYTES || false !== stripos($xml, '<!DOCTYPE') || false !== strpos($xml, "\0")) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $reader   = new XMLReader();
        try {
            if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET)) {
                return null;
            }
            return self::locations($reader, $offset);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Only direct sitemap/loc and url/loc elements, not image or video locations. */
    private static function locations(XMLReader $reader, $offset) {
        while ($reader->read()) {
            if (XMLReader::ELEMENT === $reader->nodeType) {
                if (!in_array($reader->localName, array('urlset', 'sitemapindex'), true)) {
                    return null;
                }
                return self::entries($reader, $offset, 'sitemapindex' === $reader->localName);
            }
        }
        return null;
    }

    /** Iterate the records below a recognised root, without building a DOM. */
    private static function entries(XMLReader $reader, $offset, $index) {
        $item  = false;
        $urls  = array();
        $seen  = 0;
        $end   = $reader->isEmptyElement;
        while ($reader->read()) {
            if (XMLReader::END_ELEMENT === $reader->nodeType && 0 === $reader->depth) {
                $end = true;
            }
            if (XMLReader::ELEMENT !== $reader->nodeType) {
                continue;
            }
            if (1 === $reader->depth) {
                $item = ($index ? 'sitemap' : 'url') === $reader->localName;
            } elseif ($item && 2 === $reader->depth && 'loc' === $reader->localName) {
                if (++$seen <= $offset) {
                    continue;
                }
                if (count($urls) >= ($index ? self::FILES : self::PAGES)) {
                    return array('index' => $index, 'urls' => $urls, 'resume' => $seen - 1);
                }
                $url = trim($reader->readString());
                if (self::local($url)) {
                    $urls[] = $url;
                }
            }
        }
        return $end ? array('index' => $index, 'urls' => $urls, 'resume' => 0) : null;
    }
}
