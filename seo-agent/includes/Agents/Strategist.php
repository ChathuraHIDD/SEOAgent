<?php

namespace SEOAgent\Agents;

use SEOAgent\Frontend\AiVisibility;
use SEOAgent\Insights;
use SEOAgent\Llm;
use SEOAgent\Log;
use SEOAgent\Settings;
use SEOAgent\Sources\DataForSeo;
use SEOAgent\Text;

/**
 * Weekly strategy:
 *  - discovers high-value / commercial keywords and rising search behaviour,
 *  - detects keyword cannibalisation,
 *  - finds content gaps and writes draft pages for them (drafts are never published automatically),
 *  - maintains the keyword → page map that steers the Optimizer,
 *  - refreshes llms.txt for AI search engines.
 */
final class Strategist
{
    public const AGENT = 'strategist';
    private const MAX_DRAFTS_PER_WEEK = 2;

    public function run(): void
    {
        Insights::expire();
        $this->cannibalisation();
        $this->strategy();
        AiVisibility::rebuild_llms_txt();
    }

    private function cannibalisation(): void
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT query, COUNT(DISTINCT url) pages, GROUP_CONCAT(url ORDER BY impressions DESC SEPARATOR ' | ') urls, SUM(impressions) impr
             FROM {$wpdb->prefix}seo_agent_queries WHERE impressions >= 20
             GROUP BY query HAVING pages >= 2 AND impr >= 200 ORDER BY impr DESC LIMIT 15",
            ARRAY_A
        );
        foreach ($rows as $r) {
            Insights::add('cannibalisation', "Several pages compete for \"{$r['query']}\"",
                "{$r['pages']} pages split {$r['impr']} impressions: {$r['urls']}. Consolidate or differentiate so one page clearly owns this intent.", 2);
        }
    }

    /** Query trend: compare this week's top queries with the snapshot saved last week. */
    private function trends(): array
    {
        global $wpdb;
        $now = $wpdb->get_results("SELECT query, SUM(impressions) impr, SUM(clicks) clicks, MIN(position) best_pos
            FROM {$wpdb->prefix}seo_agent_queries GROUP BY query ORDER BY impr DESC LIMIT 400", OBJECT_K);
        $prev = (array) get_option('seo_agent_query_snapshot_prev', []);
        $rising = [];
        foreach ($now as $q => $r) {
            $before = (int) ($prev[$q] ?? 0);
            if ($r->impr >= 30 && ($before === 0 || $r->impr / max(1, $before) >= 1.5)) {
                $rising[] = ['query' => $q, 'impressions' => (int) $r->impr, 'previous' => $before, 'best_position' => round((float) $r->best_pos, 1)];
            }
        }
        update_option('seo_agent_query_snapshot_prev', array_map(static fn ($r) => (int) $r->impr, $now), false);
        usort($rising, static fn ($a, $b) => $b['impressions'] <=> $a['impressions']);
        return array_slice($rising, 0, 40);
    }

    private function strategy(): void
    {
        $llm = new Llm();
        if (!$llm->available()) {
            return;
        }
        global $wpdb;

        $ideas = [];
        $api = new DataForSeo();
        if ($api->configured()) {
            foreach (array_slice(Settings::lines('seed_keywords'), 0, 5) as $seed) {
                try {
                    $ideas = array_merge($ideas, $api->keyword_suggestions($seed, 40));
                } catch (\Throwable $e) {
                    Log::warn(self::AGENT, 'Keyword research failed: ' . $e->getMessage());
                }
            }
            usort($ideas, static fn ($a, $b) => ($b['volume'] * (1 + $b['cpc'])) <=> ($a['volume'] * (1 + $a['cpc'])));
            $ideas = array_slice($ideas, 0, 120);
        }

        // Queries we appear for but rank poorly on (page 2+): demand we are not yet serving well.
        $underserved = $wpdb->get_results("SELECT query, SUM(impressions) impressions, MIN(position) best_position
            FROM {$wpdb->prefix}seo_agent_queries GROUP BY query HAVING best_position > 15 AND impressions >= 30
            ORDER BY impressions DESC LIMIT 60", ARRAY_A);

        $competitor_topics = $wpdb->get_results("SELECT domain, title, h1, word_count FROM {$wpdb->prefix}seo_agent_competitor_pages
            ORDER BY first_seen DESC LIMIT 80", ARRAY_A);

        $our_pages = array_map(static fn ($p) => [
            'id' => $p->ID, 'type' => $p->post_type, 'title' => $p->post_title, 'url' => get_permalink($p),
        ], get_posts(['post_type' => (array) Settings::get('post_types'), 'post_status' => ['publish', 'draft'], 'posts_per_page' => 200, 'orderby' => 'modified']));

        $prompt = "Plan this week's SEO strategy.\n\n"
            . "KEYWORD IDEAS (volume, cpc, competition, intent, difficulty):\n" . wp_json_encode($ideas, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "RISING QUERIES (impressions now vs last week):\n" . wp_json_encode($this->trends(), JSON_UNESCAPED_UNICODE) . "\n\n"
            . "UNDERSERVED QUERIES (we appear but only on page 2+):\n" . wp_json_encode($underserved, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "COMPETITOR PAGES (recent):\n" . wp_json_encode($competitor_topics, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "OUR PAGES (incl. drafts):\n" . wp_json_encode($our_pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "CURRENT KEYWORD MAP:\n" . wp_json_encode(get_option('seo_agent_keyword_map', []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "Tasks:\n"
            . "1. keyword_map: assign the most valuable keywords (prefer strong commercial intent) to the existing page that should rank for them. One page per keyword.\n"
            . "2. content_gaps: topics with real demand that no existing page serves (not even a draft). Max " . self::MAX_DRAFTS_PER_WEEK . ", highest value first. "
            . "Prefer buying guides, comparisons and use-case pages that support product/collection pages.\n"
            . "3. insights: the most important strategic observations and actions for the owner.";

        $out = $llm->json('strategy', $prompt, [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'keyword_map' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['url' => ['type' => 'string'], 'keywords' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    'required' => ['url', 'keywords'], 'additionalProperties' => false,
                ]],
                'content_gaps' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title'          => ['type' => 'string'],
                        'primary_keyword'=> ['type' => 'string'],
                        'post_type'      => ['type' => 'string', 'enum' => ['post', 'page']],
                        'language'       => ['type' => 'string'],
                        'brief'          => ['type' => 'string', 'description' => 'Intent, outline, points to cover, pages to link to.'],
                    ],
                    'required' => ['title', 'primary_keyword', 'post_type', 'language', 'brief'], 'additionalProperties' => false,
                ]],
                'insights' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['title' => ['type' => 'string'], 'detail' => ['type' => 'string'], 'priority' => ['type' => 'integer']],
                    'required' => ['title', 'detail', 'priority'], 'additionalProperties' => false,
                ]],
            ],
            'required' => ['summary', 'keyword_map', 'content_gaps', 'insights'],
            'additionalProperties' => false,
        ], 'high', 32000);

        if (!$out) {
            return;
        }
        KeywordMap::merge($out['keyword_map']);
        foreach ($out['insights'] as $i) {
            Insights::add('strategy', $i['title'], $i['detail'], (int) $i['priority']);
        }
        foreach (array_slice($out['content_gaps'], 0, self::MAX_DRAFTS_PER_WEEK) as $gap) {
            $this->write_draft($llm, $gap, $our_pages);
        }
        Log::info(self::AGENT, 'Strategy: ' . Text::truncate($out['summary'], 600));
    }

    /** New content is always created as a DRAFT for human review – never auto-published. */
    private function write_draft(Llm $llm, array $gap, array $our_pages): void
    {
        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_title=%s AND post_status IN ('draft','publish','pending') LIMIT 1", $gap['title']
        ));
        if ($exists) {
            return;
        }
        $out = $llm->json('draft', "Write a complete, publish-ready page.\n\nBRIEF (JSON):\n" . wp_json_encode($gap, JSON_UNESCAPED_UNICODE)
            . "\n\nPAGES YOU MAY LINK TO:\n" . wp_json_encode(array_slice($our_pages, 0, 80), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nRequirements: write in the brief's language; answer the main question in the first paragraph; use <h2>/<h3> structure, "
            . "short paragraphs and lists where useful; link to 3–6 relevant pages from the list with <a href>; no invented facts, prices, "
            . "statistics, testimonials or claims – where specifics are required, write [VERIFY: …] so the editor can fill them in; "
            . "finish with 3–5 FAQs.", [
                'type' => 'object',
                'properties' => [
                    'title'            => ['type' => 'string'],
                    'seo_title'        => ['type' => 'string'],
                    'meta_description' => ['type' => 'string'],
                    'content_html'     => ['type' => 'string'],
                    'faq'              => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => ['question' => ['type' => 'string'], 'answer' => ['type' => 'string']],
                        'required' => ['question', 'answer'], 'additionalProperties' => false,
                    ]],
                ],
                'required' => ['title', 'seo_title', 'meta_description', 'content_html', 'faq'],
                'additionalProperties' => false,
            ], 'high', 32000);
        if (!$out) {
            return;
        }
        kses_init_filters();
        $id = wp_insert_post(wp_slash([
            'post_type'    => $gap['post_type'] === 'page' ? 'page' : 'post',
            'post_status'  => 'draft',
            'post_title'   => wp_strip_all_tags($out['title']),
            'post_content' => $out['content_html'],
        ]), true);
        kses_init();
        if (is_wp_error($id)) {
            return;
        }
        \SEOAgent\SeoFields::set('post', $id, 'seo_title', $out['seo_title']);
        \SEOAgent\SeoFields::set('post', $id, 'meta_description', $out['meta_description']);
        \SEOAgent\SeoFields::set('post', $id, 'focus_keyword', $gap['primary_keyword']);
        \SEOAgent\SeoFields::set('post', $id, 'faq', (string) wp_json_encode($out['faq'], JSON_UNESCAPED_UNICODE));
        update_post_meta($id, '_seo_agent_draft', 1);
        Insights::add('draft', 'Draft ready for review: ' . $out['title'],
            'Targets "' . $gap['primary_keyword'] . '". Edit and publish: ' . admin_url('post.php?action=edit&post=' . $id), 1);
        Log::info(self::AGENT, "Created draft #$id \"{$out['title']}\" for review.");
    }
}
