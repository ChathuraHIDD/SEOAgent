<?php

namespace SEOAgent\Frontend;

use SEOAgent\SeoFields;
use SEOAgent\Settings;

/**
 * Visibility in AI search (Google AI Overviews, ChatGPT Search, Perplexity, Claude, Copilot):
 *  - robots.txt rules that let AI *search* crawlers in (they cite and link to you),
 *    with a separate switch for AI *training* crawlers,
 *  - /llms.txt: a curated, machine-readable map of the site's most important pages.
 */
final class AiVisibility
{
    /**
     * Crawlers that fetch pages to answer and cite in AI search results.
     * Classic search crawlers (Googlebot, Bingbot) are deliberately never listed: they power
     * Google AI Overviews and ChatGPT/Copilot via Bing, and must never be blocked.
     */
    public const SEARCH_BOTS = ['OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Perplexity-User', 'Claude-SearchBot', 'Claude-User', 'DuckAssistBot'];

    /** Crawlers that collect data for model training (do not affect classic search ranking). */
    public const TRAINING_BOTS = ['GPTBot', 'ClaudeBot', 'Google-Extended', 'Applebot-Extended', 'CCBot', 'meta-externalagent', 'Bytespider'];

    public static function register(): void
    {
        add_filter('robots_txt', [self::class, 'robots'], 20, 2);
        add_action('init', [self::class, 'serve_llms_txt'], 1);
    }

    public static function robots(string $output, $public): string
    {
        if (!$public) {
            return $output;
        }
        // Only blocked bots get their own group. A bot with its own group ignores the "*" rules,
        // so adding "Allow: /" groups would silently lift the site's normal Disallow rules for it.
        $blocked = array_merge(
            Settings::get('allow_ai_search_bots') ? [] : self::SEARCH_BOTS,
            Settings::get('allow_ai_training_bots') ? [] : self::TRAINING_BOTS
        );
        $lines = ["\n# --- SEO Agent: AI crawlers (search bots " . (Settings::get('allow_ai_search_bots') ? 'allowed' : 'blocked')
            . ', training bots ' . (Settings::get('allow_ai_training_bots') ? 'allowed' : 'blocked') . ') ---'];
        foreach ($blocked as $bot) {
            $lines[] = "User-agent: $bot";
            $lines[] = 'Disallow: /';
            $lines[] = '';
        }
        $sitemap = (new \SEOAgent\Agents\Auditor())->sitemap_url();
        if (stripos($output, 'Sitemap:') === false) {
            $lines[] = 'Sitemap: ' . $sitemap;
        }
        return rtrim($output) . "\n" . implode("\n", $lines) . "\n";
    }

    public static function serve_llms_txt(): void
    {
        if (!Settings::get('llms_txt')) {
            return;
        }
        $path = (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path !== '/llms.txt') {
            return;
        }
        $body = (string) get_option('seo_agent_llms_txt', '');
        if ($body === '') {
            $body = self::rebuild_llms_txt();
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=86400');
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text document
        exit;
    }

    /** Build llms.txt from the pages that matter most (by search clicks), grouped by type. */
    public static function rebuild_llms_txt(): string
    {
        global $wpdb;
        $top = $wpdb->get_col($wpdb->prepare(
            "SELECT url FROM {$wpdb->prefix}seo_agent_page_metrics WHERE day >= %s GROUP BY url ORDER BY SUM(clicks) DESC LIMIT 60",
            gmdate('Y-m-d', time() - 90 * DAY_IN_SECONDS)
        ));
        $sections = [];
        $seen = [];
        foreach ($top as $url) {
            $obj = SeoFields::object_for_url($url);
            if ($obj) {
                $seen[$obj['type'] . $obj['id']] = $obj;
            }
        }
        // Fill with key collections and recent pages when search data is thin.
        foreach ((array) Settings::get('taxonomies') as $tax) {
            $terms = get_terms(['taxonomy' => $tax, 'hide_empty' => true, 'number' => 15, 'orderby' => 'count', 'order' => 'DESC']);
            foreach (is_wp_error($terms) ? [] : $terms as $t) {
                $seen['term' . $t->term_id] = ['type' => 'term', 'id' => (int) $t->term_id];
            }
        }
        foreach (get_posts(['post_type' => (array) Settings::get('post_types'), 'post_status' => 'publish', 'posts_per_page' => 40, 'fields' => 'ids']) as $id) {
            $seen['post' . $id] ??= ['type' => 'post', 'id' => (int) $id];
        }

        foreach (array_slice($seen, 0, 100) as $obj) {
            if ($obj['type'] === 'post') {
                if (get_post_status($obj['id']) !== 'publish') {
                    continue;
                }
                $label = get_post_type_object(get_post_type($obj['id']))->labels->name ?? 'Pages';
                $title = get_the_title($obj['id']);
            } else {
                $term = get_term($obj['id']);
                if (!$term || is_wp_error($term)) {
                    continue;
                }
                $label = get_taxonomy($term->taxonomy)->labels->name ?? 'Collections';
                $title = $term->name;
            }
            $desc = SeoFields::get($obj['type'], $obj['id'], 'meta_description');
            $sections[$label][] = sprintf('- [%s](%s)%s', $title, SeoFields::url($obj['type'], $obj['id']), $desc ? ': ' . $desc : '');
        }

        $summary = trim((string) (Settings::get('business_summary') ?: get_bloginfo('description')));
        $txt = '# ' . (Settings::get('brand_name') ?: get_bloginfo('name')) . "\n\n> " . str_replace("\n", ' ', $summary) . "\n\n";
        foreach ($sections as $label => $items) {
            $txt .= "## $label\n\n" . implode("\n", $items) . "\n\n";
        }
        update_option('seo_agent_llms_txt', $txt, false);
        return $txt;
    }
}
