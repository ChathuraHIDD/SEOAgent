<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\Crawler;
use SEOAgentApp\Db;
use SEOAgentApp\Issues;
use SEOAgentApp\Llm;
use SEOAgentApp\Log;
use SEOAgentApp\Site;
use SEOAgentApp\Sources\DataForSeo;
use SEOAgentApp\Text;

/**
 * Weekly competitive intelligence: rank tracking (optional DataForSEO), polite competitor crawling
 * and Claude analysis of weaknesses, ranking gaps and competitor moves.
 */
final class Competitors
{
    public const AGENT = 'competitors';

    public function __construct(private Site $site)
    {
    }

    public function run(): void
    {
        $this->rankings();
        $new = $this->crawl();
        $this->analyse($new);
    }

    public function trackedKeywords(): array
    {
        $kw = array_merge($this->site->lines('seed_keywords'), array_column(Db::all(
            'SELECT query FROM queries WHERE site_id=? GROUP BY query ORDER BY SUM(impressions) DESC LIMIT 40', [$this->site->id()]), 'query'));
        return array_slice(array_values(array_unique(array_map('mb_strtolower', array_filter($kw)))), 0, 50);
    }

    private function rankings(): void
    {
        if (!DataForSeo::configured()) {
            return;
        }
        $api = new DataForSeo((int) $this->site->config('dataforseo_location'), (string) $this->site->config('dataforseo_language'));
        $sid = $this->site->id();
        $today = gmdate('Y-m-d');
        $features = [];
        foreach ($this->trackedKeywords() as $kw) {
            try {
                $serp = $api->serp($kw);
            } catch (\Throwable $e) {
                Log::warn($sid, self::AGENT, "SERP \"$kw\": " . $e->getMessage());
                continue;
            }
            Db::exec('DELETE FROM rankings WHERE site_id=? AND keyword=? AND day=?', [$sid, $kw, $today]);
            foreach ($serp['organic'] as $r) {
                Db::insert('rankings', ['site_id' => $sid, 'day' => $today, 'keyword' => $kw, 'domain' => $r['domain'], 'url' => $r['url'], 'position' => $r['position']]);
            }
            $features[$kw] = $serp['features'];
        }
        Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', ['serp_features_' . $sid, json_encode($features)]);
        Log::info($sid, self::AGENT, 'Tracked rankings for ' . count($features) . ' keyword(s).');
    }

    private function crawl(): array
    {
        $domains = $this->site->competitorDomains();
        if (!$domains) {
            return [];
        }
        $sid = $this->site->id();
        $crawler = new Crawler();
        $perDomain = max(5, intdiv(60, count($domains)));
        $new = [];
        foreach ($domains as $domain) {
            $base = 'https://' . $domain;
            $urls = array_column(Db::all('SELECT DISTINCT url FROM rankings WHERE site_id=? AND domain=? AND day >= ? ORDER BY position LIMIT ?',
                [$sid, $domain, gmdate('Y-m-d', time() - 14 * 86400), $perDomain]), 'url');
            $known = [];
            foreach (Db::all('SELECT url, lastmod FROM competitor_pages WHERE site_id=? AND domain=?', [$sid, $domain]) as $k) {
                $known[$k['url']] = $k['lastmod'];
            }
            $lastmods = $crawler->sitemapUrls($base, 500);
            foreach ($lastmods as $u => $lm) {
                if (count($urls) >= $perDomain) {
                    break;
                }
                if (!array_key_exists($u, $known) || ($lm !== '' && $known[$u] !== $lm)) {
                    $urls[] = $u;
                }
            }
            foreach (array_slice(array_unique($urls), 0, $perDomain) as $u) {
                $p = $crawler->fetch($u, true); // honours their robots.txt
                if (!$p || ($p['status'] ?? 0) !== 200 || !isset($p['title'])) {
                    continue;
                }
                $now = Db::now();
                Db::exec('INSERT INTO competitor_pages(site_id, domain, url, title, meta_description, h1, headings, word_count, schema_types, lastmod, first_seen, last_crawled)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(site_id, url) DO UPDATE SET title=excluded.title, meta_description=excluded.meta_description,
                    h1=excluded.h1, headings=excluded.headings, word_count=excluded.word_count, schema_types=excluded.schema_types,
                    lastmod=excluded.lastmod, last_crawled=excluded.last_crawled',
                    [$sid, $domain, $u, $p['title'], $p['meta_description'], $p['h1s'][0] ?? '', implode("\n", $p['headings']), $p['word_count'],
                        implode(',', $p['schema_types']), $lastmods[$u] ?? '', $now, $now]);
                if ($known && !array_key_exists($u, $known)) {
                    $new[] = ['domain' => $domain, 'url' => $u, 'title' => $p['title']];
                }
                usleep(750000);
            }
        }
        Log::info($sid, self::AGENT, 'Competitor crawl done; ' . count($new) . ' new competitor page(s).');
        return $new;
    }

    private function analyse(array $new): void
    {
        $llm = new Llm($this->site);
        if (!$llm->available()) {
            return;
        }
        $sid = $this->site->id();
        $own = Text::host($this->site->baseUrl());
        $day = Db::value('SELECT MAX(day) FROM rankings WHERE site_id=?', [$sid]);
        $gaps = $day ? Db::all('SELECT r.keyword, r.domain, r.position, r.url,
                (SELECT MIN(o.position) FROM rankings o WHERE o.site_id=r.site_id AND o.keyword=r.keyword AND o.day=r.day AND o.domain=?) our_position
            FROM rankings r WHERE r.site_id=? AND r.day=? AND r.domain<>? AND r.position<=10 ORDER BY r.keyword, r.position LIMIT 300', [$own, $sid, $day, $own]) : [];
        $profiles = Db::all('SELECT domain, url, title, h1, word_count, schema_types FROM competitor_pages WHERE site_id=? ORDER BY last_crawled DESC LIMIT 80', [$sid]);
        if (!$gaps && !$profiles) {
            return;
        }
        $ours = Db::all('SELECT url, title, ref_type FROM pages WHERE site_id=? AND status_code=200 LIMIT 120', [$sid]);
        $out = $llm->json('competitors', "Analyse our competitive position in organic search.\n\nSERP SNAPSHOT (our_position null = not in top 20):\n"
            . json_encode($gaps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\nSERP FEATURES:\n" . (Db::value('SELECT value FROM settings WHERE key=?', ['serp_features_' . $sid]) ?? '{}')
            . "\n\nCOMPETITOR PAGES:\n" . json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nNEW COMPETITOR PAGES THIS WEEK:\n" . json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nOUR PAGES:\n" . json_encode($ours, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nIdentify competitor weaknesses to exploit, keywords where they outrank us and why, what their new pages reveal, and which keywords each of our pages should target. Be specific and actionable.",
            ['type' => 'object', 'properties' => [
                'summary' => ['type' => 'string'],
                'insights' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'], 'detail' => ['type' => 'string'], 'priority' => ['type' => 'integer']],
                    'required' => ['title', 'detail', 'priority'], 'additionalProperties' => false]],
                'keyword_map' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'url' => ['type' => 'string'], 'keywords' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    'required' => ['url', 'keywords'], 'additionalProperties' => false]],
            ], 'required' => ['summary', 'insights', 'keyword_map'], 'additionalProperties' => false], 'high', 32000);
        if (!$out) {
            return;
        }
        foreach ($out['insights'] as $i) {
            Issues::insight($sid, 'competitor', $i['title'], $i['detail'], (int) $i['priority']);
        }
        KeywordMap::merge($this->site, $out['keyword_map']);
        Log::info($sid, self::AGENT, 'Competitor analysis: ' . Text::truncate($out['summary'], 400));
    }
}
