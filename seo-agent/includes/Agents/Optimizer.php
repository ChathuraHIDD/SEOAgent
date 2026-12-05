<?php

namespace SEOAgent\Agents;

use SEOAgent\ChangeManager;
use SEOAgent\Issues;
use SEOAgent\Llm;
use SEOAgent\Log;
use SEOAgent\Metrics;
use SEOAgent\SeoFields;
use SEOAgent\Settings;
use SEOAgent\Text;

/**
 * On-page optimisation. Each run picks the pages with the highest expected payoff
 * (traffic drops first, then striking-distance / low-CTR pages, then pages with open issues,
 * then pages never optimised) and asks Claude for a concrete improvement plan.
 * Every proposed change goes through ChangeManager (validation, tiers, undo).
 */
final class Optimizer
{
    public const AGENT = 'optimizer';
    private const PAGES_PER_RUN = 4;
    private const TERMS_PER_RUN = 1;
    private const MAX_CONTENT_CHARS = 40000;

    private Llm $llm;

    public function __construct()
    {
        $this->llm = new Llm();
    }

    public function run(): void
    {
        if (!$this->llm->available()) {
            Log::warn(self::AGENT, 'Add an Anthropic API key to enable optimisation.');
            return;
        }
        foreach ($this->pick_posts() as $id) {
            $this->optimize_post($id);
        }
        foreach ($this->pick_terms() as $term_id) {
            $this->optimize_term($term_id);
        }
    }

    // ---- choosing work -------------------------------------------------------------

    private function recently_optimized(string $type, int $id): bool
    {
        $last = (int) ($type === 'post' ? get_post_meta($id, '_seo_agent_last_optimized', true) : get_term_meta($id, '_seo_agent_last_optimized', true));
        return $last > time() - (int) Settings::get('page_cooldown_days', 21) * DAY_IN_SECONDS;
    }

    /** @return int[] */
    private function pick_posts(): array
    {
        $types = (array) Settings::get('post_types');
        $protected = Settings::protected_ids();
        $picked = [];
        $consider = function (int $id) use (&$picked, $types, $protected) {
            if (count($picked) >= self::PAGES_PER_RUN || in_array($id, $picked, true) || in_array($id, $protected, true)) {
                return;
            }
            if (get_post_status($id) !== 'publish' || !in_array(get_post_type($id), $types, true) || $this->recently_optimized('post', $id)) {
                return;
            }
            $picked[] = $id;
        };

        // 1. Pages that just lost traffic (corrective action).
        foreach ((array) get_option('seo_agent_priority_urls', []) as $url) {
            $obj = SeoFields::object_for_url($url);
            if ($obj && $obj['type'] === 'post') {
                $consider($obj['id']);
            }
        }
        // 2. Highest-opportunity pages from search data.
        foreach (Metrics::opportunities(40) as $row) {
            $obj = SeoFields::object_for_url($row['url']);
            if ($obj && $obj['type'] === 'post') {
                $consider($obj['id']);
            }
        }
        // 3. Pages with open high/medium on-page issues the optimiser can fix.
        global $wpdb;
        $issue_ids = $wpdb->get_col("SELECT DISTINCT object_id FROM {$wpdb->prefix}seo_agent_issues
            WHERE status='open' AND object_type='post'
              AND type IN ('missing_meta_description','images_missing_alt','thin_content','title_length','duplicate_title','missing_seo_title','orphan_page')
            ORDER BY FIELD(severity,'high','medium','low'), last_seen DESC LIMIT 60");
        foreach ($issue_ids as $id) {
            $consider((int) $id);
        }
        // 4. Never-optimised pages (newest first) – so new sites without data still improve.
        $never = get_posts([
            'post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => 20, 'fields' => 'ids',
            'meta_query' => [['key' => '_seo_agent_last_optimized', 'compare' => 'NOT EXISTS']],
        ]);
        foreach ($never as $id) {
            $consider((int) $id);
        }
        return $picked;
    }

    /** @return int[] */
    private function pick_terms(): array
    {
        $terms = get_terms([
            'taxonomy' => (array) Settings::get('taxonomies'), 'hide_empty' => true, 'number' => 50,
            'orderby' => 'count', 'order' => 'DESC',
        ]);
        if (is_wp_error($terms)) {
            return [];
        }
        $out = [];
        foreach ($terms as $t) {
            if (!$this->recently_optimized('term', (int) $t->term_id)) {
                $out[] = (int) $t->term_id;
            }
            if (count($out) >= self::TERMS_PER_RUN) {
                break;
            }
        }
        return $out;
    }

    // ---- posts / products / pages --------------------------------------------------

    private function optimize_post(int $id): void
    {
        $post = get_post($id);
        $url = (string) get_permalink($id);
        $context = [
            'object'           => ['type' => $post->post_type, 'id' => $id, 'url' => $url],
            'language'         => SeoFields::language('post', $id),
            'current'          => [
                'post_title'       => $post->post_title,
                'seo_title'        => SeoFields::get('post', $id, 'seo_title'),
                'rendered_title'   => (string) get_post_meta($id, '_seo_agent_rendered_title', true),
                'meta_description' => SeoFields::get('post', $id, 'meta_description'),
                'focus_keyword'    => SeoFields::get('post', $id, 'focus_keyword'),
                'excerpt'          => $post->post_excerpt,
                'faq'              => json_decode(SeoFields::get('post', $id, 'faq') ?: '[]', true),
                'related'          => json_decode(SeoFields::get('post', $id, 'related') ?: '[]', true),
            ],
            'content_html'     => $this->content_for_prompt($post->post_content),
            'product'          => $this->product_facts($post),
            'search_queries'   => Metrics::queries_for($url, 30),
            'performance_28d'  => Metrics::window($url, 28, 0),
            'performance_prev' => Metrics::window($url, 28, 28),
            'open_issues'      => Issues::for_object('post', $id),
            'traffic_dropped'  => in_array(Metrics::normalize($url), array_map([Metrics::class, 'normalize'], (array) get_option('seo_agent_priority_urls', [])), true),
            'target_keywords'  => $this->target_keywords($url),
            'competitors'      => $this->competitor_context(Metrics::queries_for($url, 5)),
            'internal_link_candidates' => $this->link_candidates($post),
            'past_changes_on_this_page' => $this->history('post', $id),
        ];
        $images = $this->images($post);
        $context['images'] = array_map(static fn ($i) => array_diff_key($i, ['b64' => 1, 'mime' => 1]), $images);

        $prompt = [['type' => 'text', 'text' => $this->instructions('post') . "\n\nPAGE CONTEXT (JSON):\n" . wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]];
        foreach ($images as $img) {
            if (!empty($img['b64'])) {
                $prompt[] = ['type' => 'text', 'text' => "Image attachment_id {$img['attachment_id']}:"];
                $prompt[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $img['mime'], 'data' => $img['b64']]];
            }
        }

        $plan = $this->llm->json('optimize_post', $prompt, $this->schema(['seo_title', 'meta_description', 'focus_keyword', 'post_title', 'content', 'excerpt', 'faq', 'related']), 'high', 32000);
        update_post_meta($id, '_seo_agent_last_optimized', time());
        if (!$plan) {
            return;
        }
        $this->apply_plan('post', $id, $plan, $post->post_type === 'product');
    }

    // ---- collections / categories --------------------------------------------------

    private function optimize_term(int $term_id): void
    {
        $term = get_term($term_id);
        if (!$term || is_wp_error($term)) {
            return;
        }
        $url = SeoFields::url('term', $term_id);
        $sample = get_posts([
            'post_type' => 'any', 'posts_per_page' => 12, 'post_status' => 'publish',
            'tax_query' => [['taxonomy' => $term->taxonomy, 'terms' => $term_id]],
        ]);
        $context = [
            'object'          => ['type' => $term->taxonomy, 'id' => $term_id, 'url' => $url, 'name' => $term->name, 'item_count' => $term->count],
            'language'        => SeoFields::language('term', $term_id),
            'current'         => [
                'seo_title'        => SeoFields::get('term', $term_id, 'seo_title'),
                'meta_description' => SeoFields::get('term', $term_id, 'meta_description'),
                'focus_keyword'    => SeoFields::get('term', $term_id, 'focus_keyword'),
                'term_description' => SeoFields::get('term', $term_id, 'term_description'),
                'faq'              => json_decode(SeoFields::get('term', $term_id, 'faq') ?: '[]', true),
            ],
            'items_in_collection' => array_map(static fn ($p) => ['title' => $p->post_title, 'excerpt' => Text::truncate(Text::plain($p->post_excerpt ?: $p->post_content), 200)], $sample),
            'search_queries'  => Metrics::queries_for($url, 30),
            'performance_28d' => Metrics::window($url, 28, 0),
            'target_keywords' => $this->target_keywords($url),
            'competitors'     => $this->competitor_context(Metrics::queries_for($url, 5)),
            'past_changes_on_this_page' => $this->history('term', $term_id),
        ];
        $plan = $this->llm->json('optimize_term',
            $this->instructions('term') . "\n\nCOLLECTION CONTEXT (JSON):\n" . wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            $this->schema(['seo_title', 'meta_description', 'focus_keyword', 'term_description', 'faq']), 'high', 16000);
        update_term_meta($term_id, '_seo_agent_last_optimized', time());
        if ($plan) {
            $this->apply_plan('term', $term_id, $plan, false);
        }
    }

    // ---- plan execution -------------------------------------------------------------

    private function apply_plan(string $type, int $id, array $plan, bool $is_product): void
    {
        $n = 0;
        foreach ($plan['changes'] ?? [] as $ch) {
            $field = (string) ($ch['field'] ?? '');
            if ($field === 'excerpt' && !$is_product) {
                continue; // the excerpt is only worth changing as a product's short description
            }
            $n += ChangeManager::propose($type, $id, $field, (string) ($ch['value'] ?? ''), (string) ($ch['reason'] ?? ''), self::AGENT) ? 1 : 0;
        }
        foreach ($plan['alt_texts'] ?? [] as $alt) {
            $aid = (int) ($alt['attachment_id'] ?? 0);
            if ($aid && get_post_type($aid) === 'attachment') {
                $n += ChangeManager::propose('attachment', $aid, 'alt_text', (string) $alt['alt'], 'Descriptive alt text for accessibility and image search.', self::AGENT) ? 1 : 0;
            }
        }
        Log::info(self::AGENT, sprintf('%s #%d: %d change(s) proposed. %s', $type, $id, $n, Text::truncate((string) ($plan['analysis'] ?? ''), 400)));
    }

    private function schema(array $fields): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'analysis' => ['type' => 'string', 'description' => 'Two to four sentences: search intent, main problems, what you changed and why.'],
                'primary_keyword' => ['type' => 'string'],
                'changes' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'field'  => ['type' => 'string', 'enum' => $fields],
                            'value'  => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                        ],
                        'required' => ['field', 'value', 'reason'],
                        'additionalProperties' => false,
                    ],
                ],
                'alt_texts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'attachment_id' => ['type' => 'integer'],
                            'alt'           => ['type' => 'string'],
                        ],
                        'required' => ['attachment_id', 'alt'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['analysis', 'primary_keyword', 'changes', 'alt_texts'],
            'additionalProperties' => false,
        ];
    }

    private function instructions(string $kind): string
    {
        $what = $kind === 'term' ? 'a product collection / category page' : 'a page of the website';
        return <<<TXT
You are optimising {$what}. Study the context: the queries people already use to find it (with impressions and position),
its current titles and copy, open technical issues, competitor pages ranking for the same queries, and how earlier changes performed.

Decide the single primary keyword (the highest-value query with clear commercial or informational intent that this page should own),
then propose only the changes that will measurably improve rankings, click-through rate or AI-answer visibility.

Fields you may change (only include a field when your version is clearly better than the current one):
- seo_title: the <title> shown in search results.
- meta_description: the snippet shown in search results.
- focus_keyword: the primary keyword.
- post_title: the visible H1 – change rarely, only when it misses the main intent.
- content: the full HTML body. Only rewrite when content is thin, off-intent or missing what searchers need. Keep every existing
  link, image, shortcode, block comment (<!-- wp:... -->) and fact. Add helpful sections with <h2>/<h3>, direct answers and specifics.
  Weave in internal links (<a href="URL">) to relevant pages from internal_link_candidates where natural.
- excerpt: for WooCommerce products this is the short description beside the buy button – make it persuasive and specific.
- term_description: the intro copy of a collection page (HTML allowed, 80–250 words, factual, with internal links where useful).
- faq: a JSON array string like [{"question":"…","answer":"…"}] with 3–6 questions real buyers ask (use the search queries).
  Answers are 1–3 factual sentences that stand on their own – this feeds FAQ schema and AI answer engines.
- related: a JSON array string of 3–6 post IDs from internal_link_candidates that a visitor of this page would genuinely want next.

alt_texts: for each listed image whose current alt is empty or poor, give a literal, concise description (use the image itself if attached).

If the page is already strong, return an empty changes list. Never invent facts, prices or claims.
TXT;
    }

    // ---- context builders -----------------------------------------------------------

    private function content_for_prompt(string $html): string
    {
        if (mb_strlen($html) <= self::MAX_CONTENT_CHARS) {
            return $html;
        }
        // Very long pages: the model sees the beginning and is told not to rewrite the body.
        return mb_substr($html, 0, self::MAX_CONTENT_CHARS) . "\n<!-- CONTENT TRUNCATED FOR LENGTH: do NOT propose a 'content' change for this page. -->";
    }

    private function product_facts(\WP_Post $post): ?array
    {
        if ($post->post_type !== 'product' || !function_exists('wc_get_product')) {
            return null;
        }
        $p = wc_get_product($post->ID);
        if (!$p) {
            return null;
        }
        $attrs = [];
        foreach ($p->get_attributes() as $attr) {
            $attrs[wc_attribute_label($attr->get_name())] = $attr->is_taxonomy()
                ? implode(', ', wc_get_product_terms($post->ID, $attr->get_name(), ['fields' => 'names']))
                : implode(', ', $attr->get_options());
        }
        return [
            'sku'          => $p->get_sku(),
            'price'        => $p->get_price(),
            'currency'     => get_woocommerce_currency(),
            'in_stock'     => $p->is_in_stock(),
            'categories'   => wp_get_post_terms($post->ID, 'product_cat', ['fields' => 'names']),
            'tags'         => wp_get_post_terms($post->ID, 'product_tag', ['fields' => 'names']),
            'attributes'   => $attrs,
            'rating'       => $p->get_average_rating(),
            'review_count' => $p->get_review_count(),
        ];
    }

    /** Images on the page, with small inline copies of those lacking alt text for vision. */
    private function images(\WP_Post $post): array
    {
        $ids = [];
        if ($t = get_post_thumbnail_id($post)) {
            $ids[] = (int) $t;
        }
        if ($post->post_type === 'product') {
            $ids = array_merge($ids, array_filter(array_map('intval', explode(',', (string) get_post_meta($post->ID, '_product_image_gallery', true)))));
        }
        if (preg_match_all('/wp-image-(\d+)/', $post->post_content, $m)) {
            $ids = array_merge($ids, array_map('intval', $m[1]));
        }
        $out = [];
        $attached = 0;
        foreach (array_slice(array_unique($ids), 0, 12) as $aid) {
            $alt = (string) get_post_meta($aid, '_wp_attachment_image_alt', true);
            $row = [
                'attachment_id' => $aid,
                'filename'      => basename((string) get_attached_file($aid)),
                'current_alt'   => $alt,
                'caption'       => wp_get_attachment_caption($aid),
            ];
            if (trim($alt) === '' && $attached < 4) {
                [$b64, $mime] = $this->image_b64($aid);
                if ($b64) {
                    $row['b64'] = $b64;
                    $row['mime'] = $mime;
                    $attached++;
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    private function image_b64(int $aid): array
    {
        $file = get_attached_file($aid);
        if (!$file) {
            return [null, null];
        }
        $meta = wp_get_attachment_metadata($aid);
        foreach (['medium_large', 'medium', 'large'] as $size) {
            if (!empty($meta['sizes'][$size]['file'])) {
                $candidate = path_join(dirname($file), $meta['sizes'][$size]['file']);
                if (file_exists($candidate)) {
                    $file = $candidate;
                    break;
                }
            }
        }
        $mime = (string) (wp_check_filetype($file)['type'] ?? '');
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) || !file_exists($file) || filesize($file) > 3_500_000) {
            return [null, null];
        }
        return [base64_encode((string) file_get_contents($file)), $mime];
    }

    private function link_candidates(\WP_Post $post): array
    {
        $args = [
            'post_type' => (array) Settings::get('post_types'), 'post_status' => 'publish', 'posts_per_page' => 30,
            'post__not_in' => [$post->ID], 'orderby' => 'modified', 'order' => 'DESC',
        ];
        $tax = $post->post_type === 'product' ? 'product_cat' : 'category';
        $terms = wp_get_post_terms($post->ID, $tax, ['fields' => 'ids']);
        if (!is_wp_error($terms) && $terms) {
            $args['tax_query'] = [['taxonomy' => $tax, 'terms' => $terms]];
        }
        $posts = get_posts($args);
        if (count($posts) < 10) {
            unset($args['tax_query']);
            $posts = array_merge($posts, get_posts(['posts_per_page' => 20] + $args));
        }
        $lang = SeoFields::language('post', $post->ID);
        $out = [];
        foreach ($posts as $p) {
            if (SeoFields::language('post', $p->ID) !== $lang) {
                continue; // never cross-link languages
            }
            $out[$p->ID] = ['id' => $p->ID, 'type' => $p->post_type, 'title' => $p->post_title, 'url' => get_permalink($p)];
        }
        return array_values(array_slice($out, 0, 30, true));
    }

    private function target_keywords(string $url): array
    {
        $map = (array) get_option('seo_agent_keyword_map', []);
        return $map[Metrics::normalize($url)] ?? [];
    }

    private function competitor_context(array $queries): array
    {
        global $wpdb;
        $out = [];
        $own = \SEOAgent\Settings::site_domain();
        foreach ($queries as $q) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT r.domain, r.position, r.url, c.title, c.meta_description, c.h1, c.headings, c.word_count, c.schema_types
                 FROM {$wpdb->prefix}seo_agent_rankings r
                 LEFT JOIN {$wpdb->prefix}seo_agent_competitor_pages c ON c.url = r.url
                 WHERE r.keyword=%s AND r.day=(SELECT MAX(day) FROM {$wpdb->prefix}seo_agent_rankings WHERE keyword=%s)
                 AND r.domain <> %s ORDER BY r.position ASC LIMIT 3",
                $q['query'], $q['query'], $own
            ), ARRAY_A);
            foreach ($rows as &$r) {
                $r['headings'] = Text::truncate((string) $r['headings'], 600);
            }
            if ($rows) {
                $out[] = ['query' => $q['query'], 'top_competitors' => $rows];
            }
        }
        return $out;
    }

    private function history(string $type, int $id): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT field, status, applied_at, LEFT(new_value, 300) new_value, outcome
             FROM {$wpdb->prefix}seo_agent_changes WHERE object_type=%s AND object_id=%d ORDER BY id DESC LIMIT 10",
            $type, $id
        ), ARRAY_A);
    }
}
