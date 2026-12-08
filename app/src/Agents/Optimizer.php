<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\ChangeManager;
use SEOAgentApp\Db;
use SEOAgentApp\Http;
use SEOAgentApp\Issues;
use SEOAgentApp\Llm;
use SEOAgentApp\Log;
use SEOAgentApp\Metrics;
use SEOAgentApp\Site;
use SEOAgentApp\Text;

/**
 * Picks the pages with the highest expected payoff and has Claude write concrete improvements:
 * SEO titles, meta descriptions, headings, descriptions/copy, short descriptions and image alt text.
 */
final class Optimizer
{
    public const AGENT = 'optimizer';
    private const PER_RUN = 5;
    private const MAX_CONTENT = 40000;

    private Llm $llm;

    public function __construct(private Site $site)
    {
        $this->llm = new Llm($site);
    }

    public function run(): void
    {
        if (!$this->llm->available()) {
            Log::warn($this->site->id(), self::AGENT, 'Add your Anthropic API key in Settings to start optimising.');
            return;
        }
        foreach ($this->pick() as $page) {
            $this->optimize($page);
        }
    }

    private function pick(): array
    {
        $sid = $this->site->id();
        $cool = gmdate('Y-m-d H:i:s', time() - (int) $this->site->config('page_cooldown_days') * 86400);
        $eligible = static fn (?array $p) => $p && $p['ref_id'] !== '' && ($p['last_optimized'] === null || $p['last_optimized'] < $cool);
        $byUrl = static fn (string $u) => Db::one('SELECT * FROM pages WHERE site_id=? AND (url=? OR url=? OR url=?)', [$sid, $u, $u . '/', rtrim($u, '/')]);

        $picked = [];
        $add = function (?array $p) use (&$picked, $eligible) {
            if (count($picked) < self::PER_RUN && $eligible($p) && !isset($picked[$p['id']]) && !$this->site->isProtected($p['url'])) {
                $picked[$p['id']] = $p;
            }
        };
        // 1. Traffic drops.
        foreach (json_decode((string) Db::value('SELECT value FROM settings WHERE key=?', ['priority_' . $sid]) ?: '[]', true) as $u) {
            $add($byUrl($u));
        }
        // 2. Biggest search opportunities.
        foreach (Metrics::opportunities($sid, 40) as $o) {
            $add($byUrl($o['url']));
        }
        // 3. Pages with fixable on-page issues.
        foreach (Db::all("SELECT p.* FROM pages p JOIN issues i ON i.site_id=p.site_id AND i.url=p.url
            WHERE p.site_id=? AND i.status='open' AND i.type IN ('missing_meta_description','meta_description_length','missing_title','title_length','images_missing_alt','duplicate_title','h1_count','thin_content')
            GROUP BY p.id ORDER BY MIN(CASE i.severity WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END) LIMIT 60", [$sid]) as $p) {
            $add($p);
        }
        // 4. Never optimised (products and collections first).
        foreach (Db::all("SELECT * FROM pages WHERE site_id=? AND last_optimized IS NULL AND status_code=200
            ORDER BY CASE ref_type WHEN 'product' THEN 0 WHEN 'collection' THEN 1 WHEN 'product_cat' THEN 1 ELSE 2 END LIMIT 40", [$sid]) as $p) {
            $add($p);
        }
        return array_values($picked);
    }

    private function optimize(array $page): void
    {
        $sid = $this->site->id();
        $connector = $this->site->connector();
        Db::update('pages', ['last_optimized' => Db::now()], ['id' => $page['id']]);

        $state = $connector->read($page['ref_type'], $page['ref_id']);
        if (!$state) {
            Log::warn($sid, self::AGENT, "Could not read {$page['url']}.");
            return;
        }
        $url = $state['url'] ?? $page['url'];
        $fields = $connector->fields($page['ref_type']);

        $context = [
            'page'          => ['url' => $url, 'type' => $page['ref_type'], 'platform' => $this->site->platform()],
            'language'      => $state['language'] ?? $page['lang'] ?? '',
            'current'       => array_intersect_key($state, array_flip(['title', 'seo_title', 'meta_description', 'excerpt'])),
            'content_html'  => $this->clip((string) ($state['content'] ?? '')),
            'facts'         => $state['facts'] ?? [],
            'search_queries'=> Metrics::queriesFor($sid, $url, 30),
            'performance_28d' => Metrics::window($sid, $url, 28, 0),
            'performance_prev_28d' => Metrics::window($sid, $url, 28, 28),
            'open_issues'   => Issues::forUrl($sid, $page['url']),
            'target_keywords' => $this->keywords($url),
            'competitors'   => $this->competitors(array_slice(Metrics::queriesFor($sid, $url, 5), 0, 5)),
            'internal_link_candidates' => $this->linkCandidates($page),
            'past_changes'  => Db::all('SELECT field, status, applied_at, substr(new_value,1,300) new_value, outcome FROM changes WHERE site_id=? AND url=? ORDER BY id DESC LIMIT 10', [$sid, $url]),
            'editable_fields' => $fields,
        ];
        $images = array_slice($state['images'] ?? [], 0, 12);
        $context['images'] = array_map(static fn ($i) => ['image_id' => $i['id'], 'src' => $i['src'], 'current_alt' => $i['alt']], $images);

        $blocks = [['type' => 'text', 'text' => $this->instructions($fields, !empty($state['content_is_text'])) . "\n\nPAGE CONTEXT (JSON):\n" . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]];
        $attached = 0;
        foreach ($images as $img) {
            if (trim((string) $img['alt']) === '' && $attached < 4 && ($b = $this->imageB64($img['src']))) {
                $blocks[] = ['type' => 'text', 'text' => 'Image image_id ' . $img['id'] . ':'];
                $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $b[1], 'data' => $b[0]]];
                $attached++;
            }
        }

        $plan = $this->llm->json('optimize', $blocks, $this->schema($fields ?: ['seo_title']), 'high', 32000);
        if (!$plan) {
            return;
        }
        $n = 0;
        foreach ($plan['changes'] as $ch) {
            if (in_array($ch['field'], $fields, true)) {
                $n += ChangeManager::propose($this->site, $page['ref_type'], $page['ref_id'], $url, $ch['field'], (string) $ch['value'], $state, (string) $ch['reason'], self::AGENT) ? 1 : 0;
            }
        }
        $imgIds = array_column($images, 'alt', 'id');
        foreach ($plan['alt_texts'] as $alt) {
            $id = (string) $alt['image_id'];
            if (array_key_exists($id, $imgIds)) {
                $n += ChangeManager::propose($this->site, 'image', $id, $url, 'alt_text', (string) $alt['alt'], ['alt_text' => (string) $imgIds[$id]], 'Descriptive alt text for accessibility and image search.', self::AGENT) ? 1 : 0;
            }
        }
        Log::info($sid, self::AGENT, sprintf('%s: %d improvement(s). %s', $url, $n, Text::truncate((string) $plan['analysis'], 300)));
    }

    private function clip(string $html): string
    {
        return mb_strlen($html) <= self::MAX_CONTENT ? $html
            : mb_substr($html, 0, self::MAX_CONTENT) . "\n<!-- CONTENT TRUNCATED: do NOT propose a 'content' change for this page. -->";
    }

    private function imageB64(string $src): ?array
    {
        if ($src === '' || !str_starts_with($src, 'http')) {
            return null;
        }
        // Ask CDNs for a small rendition where the platform supports it.
        $u = str_contains($src, 'cdn.shopify.com') ? $src . (str_contains($src, '?') ? '&' : '?') . 'width=800' : $src;
        $r = Http::get($u, ['timeout' => 20]);
        $mime = strtolower(explode(';', $r['headers']['content-type'] ?? '')[0]);
        if ($r['status'] !== 200 || !in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) || strlen($r['body']) > 3_500_000) {
            return null;
        }
        return [base64_encode($r['body']), $mime];
    }

    private function keywords(string $url): array
    {
        $map = json_decode((string) Db::value('SELECT value FROM settings WHERE key=?', ['kwmap_' . $this->site->id()]) ?: '{}', true) ?: [];
        return $map[Text::normalizeUrl($url)] ?? [];
    }

    private function competitors(array $queries): array
    {
        $out = [];
        $own = Text::host($this->site->baseUrl());
        foreach ($queries as $q) {
            $rows = Db::all('SELECT r.domain, r.position, r.url, c.title, c.meta_description, c.h1, substr(c.headings,1,600) headings, c.word_count, c.schema_types
                FROM rankings r LEFT JOIN competitor_pages c ON c.site_id=r.site_id AND c.url=r.url
                WHERE r.site_id=? AND r.keyword=? AND r.day=(SELECT MAX(day) FROM rankings WHERE site_id=? AND keyword=?) AND r.domain<>?
                ORDER BY r.position LIMIT 3', [$this->site->id(), $q['query'], $this->site->id(), $q['query'], $own]);
            if ($rows) {
                $out[] = ['query' => $q['query'], 'top_competitors' => $rows];
            }
        }
        return $out;
    }

    private function linkCandidates(array $page): array
    {
        $lang = (string) $page['lang'];
        return Db::all("SELECT url, title FROM pages WHERE site_id=? AND id<>? AND status_code=200 AND (lang=? OR ?='') AND title<>''
            ORDER BY CASE WHEN ref_type=? THEN 0 ELSE 1 END, RANDOM() LIMIT 30", [$this->site->id(), $page['id'], $lang, $lang, $page['ref_type']]);
    }

    private function instructions(array $fields, bool $contentIsText): string
    {
        $list = implode(', ', $fields);
        $contentRule = $contentIsText
            ? '- content is plain extracted text here (read-only site): do not propose a content change.'
            : "- content: the full HTML body/description. Only rewrite when it is thin, off-intent or missing what searchers need. Keep every existing link, image, shortcode, block comment and fact. Add helpful sections (<h2>/<h3>), direct answers and specifics, and weave in 2–4 internal links (<a href=\"URL\">) to relevant pages from internal_link_candidates.";
        return <<<TXT
Optimise this page. Study the queries people already use to find it (impressions, position), its current titles and copy,
open issues, competitor pages ranking for the same queries, and how earlier changes performed.
Decide the primary keyword (the highest-value query with clear intent this page should own), then propose only changes that will
measurably improve rankings, click-through rate or AI-answer visibility.

Fields you may change on this page: $list
- seo_title: the <title> in search results.  - meta_description: the search snippet.
- title: the visible H1 / product or collection name – change rarely, only if it misses the main intent.
$contentRule
- excerpt: a WooCommerce product's short description beside the buy button – persuasive and specific.
alt_texts: for images whose current alt is empty or poor, give a literal, concise description (look at the attached image when present).

If the page is already strong, return an empty changes list. Never invent facts, prices or claims.
TXT;
    }

    private function schema(array $fields): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'analysis' => ['type' => 'string'],
                'primary_keyword' => ['type' => 'string'],
                'changes' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['field' => ['type' => 'string', 'enum' => array_values($fields)], 'value' => ['type' => 'string'], 'reason' => ['type' => 'string']],
                    'required' => ['field', 'value', 'reason'], 'additionalProperties' => false,
                ]],
                'alt_texts' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['image_id' => ['type' => 'string'], 'alt' => ['type' => 'string']],
                    'required' => ['image_id', 'alt'], 'additionalProperties' => false,
                ]],
            ],
            'required' => ['analysis', 'primary_keyword', 'changes', 'alt_texts'],
            'additionalProperties' => false,
        ];
    }
}
