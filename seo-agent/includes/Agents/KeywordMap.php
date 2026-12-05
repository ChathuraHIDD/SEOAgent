<?php

namespace SEOAgent\Agents;

use SEOAgent\Metrics;
use SEOAgent\SeoFields;

/**
 * Keyword → page assignments (one primary intent per page, avoids cannibalisation).
 * Stored as option seo_agent_keyword_map: normalized url => [keywords...].
 */
final class KeywordMap
{
    public static function merge(array $entries): void
    {
        $map = (array) get_option('seo_agent_keyword_map', []);
        $claimed = [];
        foreach ($map as $url => $kws) {
            foreach ((array) $kws as $k) {
                $claimed[mb_strtolower($k)] = $url;
            }
        }
        foreach ($entries as $e) {
            $url = Metrics::normalize((string) ($e['url'] ?? ''));
            if ($url === '' || !SeoFields::object_for_url((string) $e['url'])) {
                continue; // only map keywords to pages that exist on this site
            }
            foreach ((array) ($e['keywords'] ?? []) as $k) {
                $k = mb_strtolower(trim((string) $k));
                if ($k === '') {
                    continue;
                }
                // A keyword belongs to one page only; the newest assignment wins.
                if (isset($claimed[$k]) && $claimed[$k] !== $url) {
                    $map[$claimed[$k]] = array_values(array_diff((array) $map[$claimed[$k]], [$k]));
                }
                $map[$url] = array_values(array_unique(array_merge((array) ($map[$url] ?? []), [$k])));
                $claimed[$k] = $url;
            }
            $map[$url] = array_slice($map[$url] ?? [], 0, 8);
        }
        update_option('seo_agent_keyword_map', array_filter($map), false);
    }
}
