<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\Db;
use SEOAgentApp\Site;
use SEOAgentApp\Text;

/**
 * Keyword → page assignments: each keyword belongs to one page (prevents cannibalisation).
 */
final class KeywordMap
{
    public static function get(Site $site): array
    {
        return json_decode((string) Db::value('SELECT value FROM settings WHERE key=?', ['kwmap_' . $site->id()]) ?: '{}', true) ?: [];
    }

    public static function merge(Site $site, array $entries): void
    {
        $map = self::get($site);
        $owner = [];
        foreach ($map as $url => $kws) {
            foreach ($kws as $k) {
                $owner[$k] = $url;
            }
        }
        $known = array_flip(array_map([Text::class, 'normalizeUrl'], array_column(Db::all('SELECT url FROM pages WHERE site_id=?', [$site->id()]), 'url')));
        foreach ($entries as $e) {
            $url = Text::normalizeUrl((string) ($e['url'] ?? ''));
            if (!isset($known[$url])) {
                continue; // only real pages on this site
            }
            foreach ((array) ($e['keywords'] ?? []) as $k) {
                $k = mb_strtolower(trim((string) $k));
                if ($k === '') {
                    continue;
                }
                if (isset($owner[$k]) && $owner[$k] !== $url) {
                    $map[$owner[$k]] = array_values(array_diff($map[$owner[$k]], [$k]));
                }
                $map[$url] = array_slice(array_values(array_unique(array_merge($map[$url] ?? [], [$k]))), 0, 8);
                $owner[$k] = $url;
            }
        }
        Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',
            ['kwmap_' . $site->id(), json_encode(array_filter($map))]);
    }
}
