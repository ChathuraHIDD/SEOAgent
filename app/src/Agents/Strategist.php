<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\Db;
use SEOAgentApp\Issues;
use SEOAgentApp\Llm;
use SEOAgentApp\Log;
use SEOAgentApp\Site;
use SEOAgentApp\Sources\DataForSeo;
use SEOAgentApp\Text;

/**
 * Weekly strategy: keyword discovery, rising queries, cannibalisation, content gaps and
 * draft pages (always unpublished – a person publishes them).
 */
final class Strategist
{
    public const AGENT = 'strategist';
    private const DRAFTS_PER_WEEK = 2;

    public function __construct(private Site $site)
    {
    }

    public function run(): void
    {
        $sid = $this->site->id();
        Issues::expireInsights($sid);

        foreach (Db::all("SELECT query, COUNT(DISTINCT url) pages, GROUP_CONCAT(url, ' | ') urls, SUM(impressions) impr FROM queries
            WHERE site_id=? AND impressions >= 20 GROUP BY query HAVING pages >= 2 AND impr >= 200 ORDER BY impr DESC LIMIT 15", [$sid]) as $r) {
            Issues::insight($sid, 'cannibalisation', "Several pages compete for \"{$r['query']}\"",
                "{$r['pages']} pages split {$r['impr']} impressions: {$r['urls']}. Consolidate or differentiate so one page owns this intent.", 2);
        }

        $llm = new Llm($this->site);
        if (!$llm->available()) {
            return;
        }

        $ideas = [];
        if (DataForSeo::configured()) {
            $api = new DataForSeo((int) $this->site->config('dataforseo_location'), (string) $this->site->config('dataforseo_language'));
            foreach (array_slice($this->site->lines('seed_keywords'), 0, 5) as $seed) {
                try {
                    $ideas = array_merge($ideas, $api->keywordIdeas($seed, 40));
                } catch (\Throwable $e) {
                    Log::warn($sid, self::AGENT, 'Keyword research: ' . $e->getMessage());
                }
            }
            usort($ideas, static fn ($a, $b) => ($b['volume'] * (1 + $b['cpc'])) <=> ($a['volume'] * (1 + $a['cpc'])));
            $ideas = array_slice($ideas, 0, 120);
        }

        $now = [];
        foreach (Db::all('SELECT query, SUM(impressions) impr FROM queries WHERE site_id=? GROUP BY query ORDER BY impr DESC LIMIT 400', [$sid]) as $r) {
            $now[$r['query']] = (int) $r['impr'];
        }
        $prev = json_decode((string) Db::value('SELECT value FROM settings WHERE key=?', ['qsnap_' . $sid]) ?: '{}', true) ?: [];
        $rising = [];
        foreach ($now as $q => $impr) {
            if ($impr >= 30 && (!isset($prev[$q]) || $impr / max(1, $prev[$q]) >= 1.5)) {
                $rising[] = ['query' => $q, 'impressions' => $impr, 'previous' => $prev[$q] ?? 0];
            }
        }
        Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', ['qsnap_' . $sid, json_encode($now)]);

        $underserved = Db::all('SELECT query, SUM(impressions) impressions, MIN(position) best_position FROM queries WHERE site_id=?
            GROUP BY query HAVING MIN(position) > 15 AND SUM(impressions) >= 30 ORDER BY impressions DESC LIMIT 60', [$sid]);
        $competitorPages = Db::all('SELECT domain, title, h1, word_count FROM competitor_pages WHERE site_id=? ORDER BY first_seen DESC LIMIT 80', [$sid]);
        $ours = Db::all('SELECT url, title, ref_type FROM pages WHERE site_id=? LIMIT 250', [$sid]);
        $lang = (string) (Db::value("SELECT lang FROM pages WHERE site_id=? AND lang<>'' GROUP BY lang ORDER BY COUNT(*) DESC LIMIT 1", [$sid]) ?? '');

        $out = $llm->json('strategy', "Plan this week's SEO strategy for the site (main language: $lang).\n\n"
            . 'KEYWORD IDEAS: ' . json_encode($ideas, JSON_UNESCAPED_UNICODE) . "\n\nRISING QUERIES: " . json_encode(array_slice($rising, 0, 40), JSON_UNESCAPED_UNICODE)
            . "\n\nUNDERSERVED QUERIES (we only reach page 2+): " . json_encode($underserved, JSON_UNESCAPED_UNICODE)
            . "\n\nCOMPETITOR PAGES: " . json_encode($competitorPages, JSON_UNESCAPED_UNICODE)
            . "\n\nOUR PAGES: " . json_encode($ours, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nCURRENT KEYWORD MAP: " . json_encode(KeywordMap::get($this->site), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\n1. keyword_map: assign valuable keywords (prefer commercial intent) to the existing page that should rank for each; one page per keyword."
            . "\n2. content_gaps: up to " . self::DRAFTS_PER_WEEK . " topics with real demand no page serves (buying guides, comparisons, use cases supporting product/collection pages)."
            . "\n3. insights: the most important strategic actions for the owner.",
            ['type' => 'object', 'properties' => [
                'summary' => ['type' => 'string'],
                'keyword_map' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'keywords' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['url', 'keywords'], 'additionalProperties' => false]],
                'content_gaps' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'], 'primary_keyword' => ['type' => 'string'], 'language' => ['type' => 'string'], 'brief' => ['type' => 'string']],
                    'required' => ['title', 'primary_keyword', 'language', 'brief'], 'additionalProperties' => false]],
                'insights' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'detail' => ['type' => 'string'], 'priority' => ['type' => 'integer']], 'required' => ['title', 'detail', 'priority'], 'additionalProperties' => false]],
            ], 'required' => ['summary', 'keyword_map', 'content_gaps', 'insights'], 'additionalProperties' => false], 'high', 32000);
        if (!$out) {
            return;
        }
        KeywordMap::merge($this->site, $out['keyword_map']);
        foreach ($out['insights'] as $i) {
            Issues::insight($sid, 'strategy', $i['title'], $i['detail'], (int) $i['priority']);
        }
        foreach (array_slice($out['content_gaps'], 0, self::DRAFTS_PER_WEEK) as $gap) {
            $this->draft($llm, $gap, $ours);
        }
        Log::info($sid, self::AGENT, 'Strategy: ' . Text::truncate($out['summary'], 500));
    }

    private function draft(Llm $llm, array $gap, array $ours): void
    {
        $sid = $this->site->id();
        if (Db::value('SELECT 1 FROM insights WHERE site_id=? AND kind=? AND title LIKE ?', [$sid, 'draft', '%' . $gap['title'] . '%'])) {
            return;
        }
        $d = $llm->json('draft', "Write a complete, publish-ready page.\n\nBRIEF: " . json_encode($gap, JSON_UNESCAPED_UNICODE)
            . "\n\nPAGES YOU MAY LINK TO: " . json_encode(array_slice($ours, 0, 80), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nWrite in the brief's language. Answer the main question in the first paragraph; use <h2>/<h3>, short paragraphs and lists; link to 3–6 relevant pages with <a href>; "
            . 'no invented facts, prices, statistics or testimonials – write [VERIFY: …] where a specific is needed; end with 3–5 FAQs (as <h3> question + <p> answer).',
            ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'seo_title' => ['type' => 'string'], 'meta_description' => ['type' => 'string'], 'content_html' => ['type' => 'string']],
                'required' => ['title', 'seo_title', 'meta_description', 'content_html'], 'additionalProperties' => false], 'high', 32000);
        if (!$d) {
            return;
        }
        $editUrl = $this->site->connector()->createDraft($d['title'], $d['content_html'], $d['seo_title'], $d['meta_description']);
        Issues::insight($sid, 'draft', 'New page drafted: ' . $d['title'],
            ($editUrl ? "Saved as an unpublished draft – review and publish: $editUrl" : "Copy this into your site:\n\n" . $d['content_html'])
            . "\n\nTargets: {$gap['primary_keyword']}\nSEO title: {$d['seo_title']}\nMeta description: {$d['meta_description']}", 1);
        Log::info($sid, self::AGENT, "Drafted \"{$d['title']}\"" . ($editUrl ? ' on the site (unpublished).' : ' as a recommendation.'));
    }
}
