<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\Crawler;
use SEOAgentApp\Db;
use SEOAgentApp\Http;
use SEOAgentApp\Issues;
use SEOAgentApp\Log;
use SEOAgentApp\Site;
use SEOAgentApp\Sources\SearchConsole;
use SEOAgentApp\Text;

/**
 * Technical SEO audit for any platform:
 *  1. syncs the site's inventory (pages, products, collections) from the connector,
 *  2. crawls pages in batches like a search engine and records issues,
 *  3. after a full pass, runs site-wide checks (duplicates, orphans, robots, sitemap, indexing).
 */
final class Auditor
{
    public const AGENT = 'auditor';
    private const BATCH = 40;
    private int $externalChecks = 0;
    private int $internalChecks = 0;

    public function __construct(private Site $site)
    {
    }

    public function run(): void
    {
        $sid = $this->site->id();
        if (!Db::value('SELECT 1 FROM pages WHERE site_id=? LIMIT 1', [$sid]) || $this->due('inventory', 86400)) {
            $this->syncInventory();
        }
        $this->siteChecks();

        $batch = Db::all('SELECT * FROM pages WHERE site_id=? ORDER BY last_crawled IS NOT NULL, last_crawled ASC LIMIT ?', [$sid, self::BATCH]);
        $crawler = new Crawler();
        $n = 0;
        foreach ($batch as $page) {
            if ($page['last_crawled'] && strtotime($page['last_crawled'] . ' UTC') > time() - 86400) {
                break; // whole site crawled within the last day
            }
            $this->auditPage($crawler, $page);
            $n++;
            usleep(300000);
        }
        if ($n) {
            Log::info($sid, self::AGENT, "Crawled $n page(s).");
        }
        $uncrawled = (int) Db::value("SELECT COUNT(*) FROM pages WHERE site_id=? AND (last_crawled IS NULL OR last_crawled < ?)",
            [$sid, gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        if ($uncrawled === 0 && $this->due('site_pass', 86400)) {
            $this->fullPassChecks();
        }
    }

    private function due(string $key, int $seconds): bool
    {
        $k = "audit_{$key}_" . $this->site->id();
        $last = (int) (Db::value('SELECT value FROM settings WHERE key=?', [$k]) ?? 0);
        if ($last > time() - $seconds) {
            return false;
        }
        Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$k, (string) time()]);
        return true;
    }

    private function syncInventory(): void
    {
        $sid = $this->site->id();
        $items = $this->site->connector()->inventory((int) $this->site->config('max_pages'));
        if (!$items) {
            Log::warn($sid, self::AGENT, 'No pages found. Check the connection or the sitemap.');
            return;
        }
        $seen = [];
        foreach ($items as $i) {
            $url = $i['url'];
            $seen[] = $url;
            Db::exec('INSERT INTO pages(site_id, url, ref_type, ref_id, title) VALUES(?,?,?,?,?)
                      ON CONFLICT(site_id, url) DO UPDATE SET ref_type=excluded.ref_type, ref_id=excluded.ref_id',
                [$sid, $url, $i['ref_type'], $i['ref_id'], $i['title']]);
        }
        // Forget pages that no longer exist.
        $in = implode(',', array_fill(0, count($seen), '?'));
        Db::exec("DELETE FROM pages WHERE site_id=? AND url NOT IN ($in)", array_merge([$sid], $seen));
        Log::info($sid, self::AGENT, sprintf('Site map refreshed: %d pages, products and collections.', count($items)));
    }

    private function auditPage(Crawler $crawler, array $page): void
    {
        $sid = $this->site->id();
        $url = $page['url'];
        $p = $crawler->fetch($url, false);
        $status = (int) ($p['status'] ?? 0);
        $set = fn (string $type, string $sev, bool $present, string $details = '') => Issues::set($sid, $url, $type, $sev, $present, $details);

        $set('bad_status', 'high', $status !== 200, $status ? "Returns HTTP $status." : 'Unreachable: ' . ($p['error'] ?? ''));
        if ($status !== 200 || !isset($p['title'])) {
            Db::update('pages', ['status_code' => $status, 'last_crawled' => Db::now()], ['id' => $page['id']]);
            return;
        }

        $tl = mb_strlen($p['title']);
        $dl = mb_strlen($p['meta_description']);
        $missingAlt = count(array_filter($p['images'], static fn ($i) => $i['alt'] === null || $i['alt'] === ''));
        $set('missing_title', 'high', $tl === 0, 'No <title>.');
        $set('title_length', 'low', $tl > 0 && ($tl < 20 || $tl > 65), "Title is $tl characters.");
        $set('missing_meta_description', 'medium', $dl === 0, 'No meta description.');
        $set('meta_description_length', 'low', $dl > 0 && ($dl < 70 || $dl > 165), "Meta description is $dl characters.");
        $set('h1_count', 'medium', count($p['h1s']) !== 1, count($p['h1s']) . ' H1 headings (expected 1).');
        $set('noindex', 'high', $p['noindex'], 'Page is set to noindex.');
        $canon = $p['canonical'];
        $set('missing_canonical', 'low', $canon === '', 'No canonical tag.');
        $set('canonical_mismatch', 'medium', $canon !== '' && Text::normalizeUrl(strtok($canon, '?')) !== Text::normalizeUrl(strtok($url, '?')), "Canonical points to $canon");
        $set('images_missing_alt', 'medium', $missingAlt > 0, "$missingAlt image(s) without alt text.");
        $set('no_structured_data', 'low', !$p['schema_types'], 'No JSON-LD structured data.');
        $set('no_viewport', 'high', !$p['viewport'], 'No mobile viewport tag.');
        $thin = $page['ref_type'] === 'product' ? 120 : 250;
        $set('thin_content', 'low', $p['word_count'] < $thin, "Only {$p['word_count']} words.");

        $broken = $this->brokenLinks(array_slice($p['external_links'], 0, 30), array_slice($p['internal_links'], 0, 60));
        $set('broken_links', 'high', (bool) $broken, 'Broken: ' . implode(', ', array_slice($broken, 0, 10)));

        Db::update('pages', [
            'title' => $p['title'], 'meta_description' => $p['meta_description'], 'h1' => $p['h1s'][0] ?? '',
            'canonical' => $canon, 'lang' => $p['lang'], 'status_code' => $status, 'word_count' => $p['word_count'],
            'simhash' => (string) $p['simhash'], 'noindex' => $p['noindex'] ? 1 : 0, 'images_missing_alt' => $missingAlt,
            'schema_types' => implode(',', $p['schema_types']), 'internal_links' => json_encode($p['internal_links']),
            'last_crawled' => Db::now(),
        ], ['id' => $page['id']]);
    }

    private function brokenLinks(array $external, array $internal): array
    {
        $known = array_flip(array_map([Text::class, 'normalizeUrl'],
            array_column(Db::all('SELECT url FROM pages WHERE site_id=? AND status_code=200', [$this->site->id()]), 'url')));
        $broken = [];
        foreach (array_merge($internal, $external) as $href) {
            $isInternal = in_array($href, $internal, true);
            if ($isInternal && isset($known[Text::normalizeUrl($href)])) {
                continue;
            }
            if ((!$isInternal && $this->externalChecks >= 40) || ($isInternal && $this->internalChecks >= 150)) {
                continue;
            }
            $cacheKey = 'link_' . md5($href);
            $cached = Db::value('SELECT value FROM settings WHERE key=?', [$cacheKey]);
            if ($cached !== null) {
                [$status, $time] = json_decode($cached, true);
                if ($time > time() - 7 * 86400) {
                    if (in_array($status, [404, 410], true) || $status >= 500) {
                        $broken[] = $href;
                    }
                    continue;
                }
            }
            $isInternal ? $this->internalChecks++ : $this->externalChecks++;
            $r = Http::request('HEAD', $href, ['timeout' => 10]);
            if (in_array($r['status'], [403, 405, 0], true)) {
                $r = Http::get($href, ['timeout' => 10, 'max_bytes' => 2048]);
            }
            Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$cacheKey, json_encode([$r['status'], time()])]);
            if (in_array($r['status'], [404, 410], true) || $r['status'] >= 500) {
                $broken[] = $href;
            }
        }
        return $broken;
    }

    // ---- site-wide ------------------------------------------------------------------

    private function siteChecks(): void
    {
        if (!$this->due('site_checks', 86400)) {
            return;
        }
        $sid = $this->site->id();
        $home = $this->site->baseUrl() . '/';
        $crawler = new Crawler();
        $robots = $crawler->robots($this->site->baseUrl());

        Issues::set($sid, $home, 'not_https', 'high', !str_starts_with($home, 'https://'), 'Site is not served over HTTPS.');
        Issues::set($sid, $home, 'robots_blocks_all', 'high', in_array('/', $robots['disallow'], true), 'robots.txt blocks the whole site for all crawlers.');
        $sitemaps = $crawler->sitemapUrls($this->site->baseUrl(), 5);
        Issues::set($sid, $home, 'no_sitemap', 'high', !$robots['sitemaps'] && count($sitemaps) <= 1, 'No XML sitemap found (and none listed in robots.txt).');

        $aiBlocked = [];
        foreach (['OAI-SearchBot', 'PerplexityBot', 'Claude-SearchBot', 'ChatGPT-User'] as $bot) {
            if (preg_match('/User-agent:\s*' . preg_quote($bot, '/') . '\s*[\r\n]+(?:[^\r\n]*[\r\n]+)*?Disallow:\s*\/\s*$/mi', $robots['raw'])) {
                $aiBlocked[] = $bot;
            }
        }
        Issues::set($sid, $home, 'ai_search_blocked', 'medium', (bool) $aiBlocked, 'robots.txt blocks AI search crawlers: ' . implode(', ', $aiBlocked) . '. They cannot cite the site in ChatGPT Search / Perplexity / Claude.');
        $llms = Http::get($this->site->baseUrl() . '/llms.txt', ['timeout' => 10]);
        Issues::set($sid, $home, 'no_llms_txt', 'low', $llms['status'] !== 200, 'No /llms.txt – a short guide to your key pages helps AI assistants.');

        $gsc = new SearchConsole((string) $this->site->config('gsc_property'));
        if ($gsc->configured() && $robots['sitemaps']) {
            try {
                $known = array_column($gsc->sitemaps(), 'path');
                foreach ($robots['sitemaps'] as $sm) {
                    if (!in_array($sm, $known, true)) {
                        $gsc->submitSitemap($sm);
                        Log::info($sid, self::AGENT, "Submitted sitemap $sm to Google.");
                    }
                }
            } catch (\Throwable $e) {
                Log::warn($sid, self::AGENT, 'Sitemap submission: ' . $e->getMessage());
            }
        }
    }

    private function fullPassChecks(): void
    {
        $sid = $this->site->id();
        $pages = Db::all('SELECT url, title, simhash, word_count, internal_links, ref_type FROM pages WHERE site_id=? AND status_code=200', [$sid]);

        // Duplicate titles.
        $byTitle = [];
        foreach ($pages as $p) {
            if ($p['title'] !== '' && $p['title'] !== null) {
                $byTitle[mb_strtolower($p['title'])][] = $p['url'];
            }
        }
        foreach ($pages as $p) {
            $dupes = array_diff($byTitle[mb_strtolower((string) $p['title'])] ?? [], [$p['url']]);
            Issues::set($sid, $p['url'], 'duplicate_title', 'medium', (bool) $dupes, 'Same title as: ' . implode(', ', array_slice($dupes, 0, 5)));
        }

        // Near-duplicate content (SimHash bands).
        $buckets = [];
        foreach ($pages as $i => $p) {
            if ((int) $p['word_count'] < 80) {
                continue;
            }
            $h = (int) $p['simhash'];
            for ($band = 0; $band < 4; $band++) {
                $buckets[$band . ':' . (($h >> ($band * 16)) & 0xFFFF)][] = $i;
            }
        }
        $dupes = [];
        foreach ($buckets as $idx) {
            if (count($idx) < 2 || count($idx) > 50) {
                continue;
            }
            foreach ($idx as $a) {
                foreach ($idx as $b) {
                    if ($a < $b && Text::hamming((int) $pages[$a]['simhash'], (int) $pages[$b]['simhash']) <= 3) {
                        $dupes[$a][$pages[$b]['url']] = true;
                        $dupes[$b][$pages[$a]['url']] = true;
                    }
                }
            }
        }
        foreach ($pages as $i => $p) {
            Issues::set($sid, $p['url'], 'duplicate_content', 'medium', isset($dupes[$i]), 'Near-duplicate of: ' . implode(', ', array_slice(array_keys($dupes[$i] ?? []), 0, 5)));
        }

        // Orphans: pages nothing links to (products are linked from collections, so skip them).
        $inbound = [];
        foreach ($pages as $p) {
            foreach (json_decode((string) $p['internal_links'], true) ?: [] as $l) {
                $inbound[Text::normalizeUrl($l)] = true;
            }
        }
        $home = Text::normalizeUrl($this->site->baseUrl());
        foreach ($pages as $p) {
            $n = Text::normalizeUrl($p['url']);
            Issues::set($sid, $p['url'], 'orphan_page', 'low', $n !== $home && $p['ref_type'] !== 'product' && !isset($inbound[$n]), 'No internal links point here.');
        }

        // Google index coverage for a sample of pages.
        $gsc = new SearchConsole((string) $this->site->config('gsc_property'));
        if ($gsc->configured()) {
            foreach (array_slice(array_column($pages, 'url'), 0, 25) as $url) {
                try {
                    $r = $gsc->inspect($url);
                } catch (\Throwable $e) {
                    Log::warn($sid, self::AGENT, 'URL inspection: ' . $e->getMessage());
                    break;
                }
                $v = $r['verdict'] ?? '';
                Issues::set($sid, $url, 'not_indexed', 'high', $v !== '' && $v !== 'PASS', trim(($r['coverageState'] ?? '') . ' ' . ($r['robotsTxtState'] ?? '')));
            }
        }
        Log::info($sid, self::AGENT, 'Full site audit pass completed.');
    }
}
