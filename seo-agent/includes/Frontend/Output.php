<?php

namespace SEOAgent\Frontend;

use SEOAgent\SeoFields;
use SEOAgent\Settings;

/**
 * Front-end output for what the agent manages:
 *  - meta title / description when no SEO plugin is active (or AIOSEO, via its filters),
 *  - visible FAQ sections + FAQPage JSON-LD (schema is only emitted where the FAQ is visible),
 *  - "related" internal-link blocks,
 *  - Organization / WebSite JSON-LD when no SEO plugin provides it,
 *  - Product schema enrichment (brand) for WooCommerce.
 */
final class Output
{
    private static array $faq_for_schema = [];

    public static function register(): void
    {
        $provider = SeoFields::provider();
        if ($provider === 'native') {
            add_filter('pre_get_document_title', [self::class, 'title'], 20);
            add_action('wp_head', [self::class, 'meta_description'], 1);
            add_action('wp_head', [self::class, 'site_schema'], 5);
        }
        if ($provider === 'aioseo') {
            add_filter('aioseo_title', static fn ($t) => self::own('seo_title') ?: $t);
            add_filter('aioseo_description', static fn ($d) => self::own('meta_description') ?: $d);
        }
        add_filter('the_content', [self::class, 'append_blocks'], 20);
        add_action('woocommerce_after_shop_loop', [self::class, 'term_faq'], 20);
        add_action('wp_footer', [self::class, 'faq_schema'], 5);
        add_filter('woocommerce_structured_data_product', [self::class, 'product_schema'], 10, 2);
        add_action('wp_head', [self::class, 'styles'], 50);
    }

    /** The agent's own value for a field on the current singular post or term archive. */
    private static function own(string $field): string
    {
        if (is_singular()) {
            return SeoFields::get('post', (int) get_queried_object_id(), $field);
        }
        if (is_category() || is_tag() || is_tax()) {
            return SeoFields::get('term', (int) get_queried_object_id(), $field);
        }
        return '';
    }

    public static function title(string $title): string
    {
        $own = self::own('seo_title');
        return $own !== '' ? $own : $title;
    }

    public static function meta_description(): void
    {
        $d = self::own('meta_description');
        if ($d === '' && is_front_page()) {
            $d = (string) get_bloginfo('description');
        }
        if ($d !== '') {
            printf("<meta name=\"description\" content=\"%s\" />\n", esc_attr($d));
            printf("<meta property=\"og:description\" content=\"%s\" />\n", esc_attr($d));
        }
        $t = self::own('seo_title');
        if ($t !== '') {
            printf("<meta property=\"og:title\" content=\"%s\" />\n", esc_attr($t));
        }
    }

    public static function append_blocks(string $content): string
    {
        if (!is_singular() || !in_the_loop() || !is_main_query()) {
            return $content;
        }
        $id = (int) get_the_ID();
        $out = $content;

        $faq = json_decode(SeoFields::get('post', $id, 'faq') ?: '[]', true);
        if ($faq) {
            $out .= self::faq_html($faq);
            self::$faq_for_schema = $faq;
        }

        $related = json_decode(SeoFields::get('post', $id, 'related') ?: '[]', true);
        if ($related) {
            $items = '';
            foreach ($related as $rid) {
                if (get_post_status((int) $rid) === 'publish') {
                    $items .= sprintf('<li><a href="%s">%s</a></li>', esc_url(get_permalink((int) $rid)), esc_html(get_the_title((int) $rid)));
                }
            }
            if ($items) {
                $out .= '<nav class="seo-agent-related" aria-label="' . esc_attr__('Related', 'seo-agent') . '"><h2>'
                    . esc_html(apply_filters('seo_agent_related_heading', __('You may also like', 'seo-agent'))) . '</h2><ul>' . $items . '</ul></nav>';
            }
        }
        return $out;
    }

    public static function term_faq(): void
    {
        if (!is_tax('product_cat')) {
            return;
        }
        $faq = json_decode(SeoFields::get('term', (int) get_queried_object_id(), 'faq') ?: '[]', true);
        if ($faq) {
            echo self::faq_html($faq); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
            self::$faq_for_schema = $faq;
        }
    }

    private static function faq_html(array $faq): string
    {
        $html = '<section class="seo-agent-faq"><h2>' . esc_html(apply_filters('seo_agent_faq_heading', __('Frequently asked questions', 'seo-agent'))) . '</h2>';
        foreach ($faq as $qa) {
            $html .= '<details><summary>' . esc_html($qa['question']) . '</summary><div>' . wp_kses_post(wpautop($qa['answer'])) . '</div></details>';
        }
        return $html . '</section>';
    }

    public static function faq_schema(): void
    {
        if (!self::$faq_for_schema) {
            return;
        }
        $entities = [];
        foreach (self::$faq_for_schema as $qa) {
            $entities[] = [
                '@type' => 'Question',
                'name' => wp_strip_all_tags($qa['question']),
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => wp_kses_post($qa['answer'])],
            ];
        }
        self::json_ld(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities]);
    }

    public static function site_schema(): void
    {
        if (!is_front_page()) {
            return;
        }
        $logo = get_theme_mod('custom_logo') ? wp_get_attachment_image_url((int) get_theme_mod('custom_logo'), 'full') : null;
        self::json_ld([
            '@context' => 'https://schema.org',
            '@graph' => array_values(array_filter([
                array_filter([
                    '@type' => 'Organization',
                    '@id'   => home_url('/#organization'),
                    'name'  => Settings::get('brand_name') ?: get_bloginfo('name'),
                    'url'   => home_url('/'),
                    'logo'  => $logo,
                    'description' => Settings::get('business_summary') ?: null,
                ]),
                [
                    '@type' => 'WebSite',
                    '@id'   => home_url('/#website'),
                    'name'  => get_bloginfo('name'),
                    'url'   => home_url('/'),
                    'publisher' => ['@id' => home_url('/#organization')],
                    'inLanguage' => get_bloginfo('language'),
                    'potentialAction' => [
                        '@type' => 'SearchAction',
                        'target' => home_url('/?s={search_term_string}'),
                        'query-input' => 'required name=search_term_string',
                    ],
                ],
            ])),
        ]);
    }

    public static function product_schema(array $markup, $product): array
    {
        if (empty($markup['brand']) && Settings::get('brand_name')) {
            $markup['brand'] = ['@type' => 'Brand', 'name' => Settings::get('brand_name')];
        }
        return $markup;
    }

    private static function json_ld(array $data): void
    {
        echo "<script type=\"application/ld+json\">" . wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "</script>\n";
    }

    public static function styles(): void
    {
        if (!is_singular() && !is_tax('product_cat')) {
            return;
        }
        echo '<style>.seo-agent-faq details{border-bottom:1px solid rgba(0,0,0,.1);padding:.75em 0}.seo-agent-faq summary{cursor:pointer;font-weight:600}'
            . '.seo-agent-related ul{list-style:none;padding:0;display:grid;gap:.5em}</style>' . "\n";
    }
}
