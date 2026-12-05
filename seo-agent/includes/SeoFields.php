<?php

namespace SEOAgent;

/**
 * Reads and writes SEO fields on posts, products, terms (collections) and images,
 * using whichever SEO plugin is active (Yoast, Rank Math, SEOPress, AIOSEO) or
 * the agent's own fields when none is installed.
 *
 * Fields:
 *   seo_title, meta_description, focus_keyword   – post | term
 *   post_title (H1), content, excerpt (short description), slug – post
 *   term_description                              – term
 *   alt_text                                      – attachment
 *   faq          – JSON list of {question, answer}; rendered as FAQ block + FAQPage schema
 *   related      – JSON list of post IDs; rendered as an internal-links block
 */
final class SeoFields
{
    public const FIELDS = [
        'seo_title', 'meta_description', 'focus_keyword', 'post_title', 'content',
        'excerpt', 'slug', 'term_description', 'alt_text', 'faq', 'related',
    ];

    public static function provider(): string
    {
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (class_exists('RankMath')) {
            return 'rankmath';
        }
        if (defined('SEOPRESS_VERSION')) {
            return 'seopress';
        }
        if (defined('AIOSEO_VERSION')) {
            return 'aioseo'; // AIOSEO stores data in its own tables – we override via its filters.
        }
        return 'native';
    }

    private const POST_KEYS = [
        'yoast'    => ['seo_title' => '_yoast_wpseo_title', 'meta_description' => '_yoast_wpseo_metadesc', 'focus_keyword' => '_yoast_wpseo_focuskw'],
        'rankmath' => ['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword'],
        'seopress' => ['seo_title' => '_seopress_titles_title', 'meta_description' => '_seopress_titles_desc', 'focus_keyword' => '_seopress_analysis_target_kw'],
        'aioseo'   => ['seo_title' => '_seo_agent_title', 'meta_description' => '_seo_agent_description', 'focus_keyword' => '_seo_agent_focus_keyword'],
        'native'   => ['seo_title' => '_seo_agent_title', 'meta_description' => '_seo_agent_description', 'focus_keyword' => '_seo_agent_focus_keyword'],
    ];

    private const TERM_KEYS = [
        'rankmath' => ['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword'],
        'seopress' => ['seo_title' => '_seopress_titles_title', 'meta_description' => '_seopress_titles_desc', 'focus_keyword' => '_seopress_analysis_target_kw'],
        'aioseo'   => ['seo_title' => '_seo_agent_title', 'meta_description' => '_seo_agent_description', 'focus_keyword' => '_seo_agent_focus_keyword'],
        'native'   => ['seo_title' => '_seo_agent_title', 'meta_description' => '_seo_agent_description', 'focus_keyword' => '_seo_agent_focus_keyword'],
        // yoast terms are handled separately (stored in an option)
    ];

    private const YOAST_TERM_KEYS = ['seo_title' => 'wpseo_title', 'meta_description' => 'wpseo_desc', 'focus_keyword' => 'wpseo_focuskw'];

    public static function get(string $type, int $id, string $field): string
    {
        switch ($type) {
            case 'post':
                $post = get_post($id);
                if (!$post) {
                    return '';
                }
                return match ($field) {
                    'post_title' => $post->post_title,
                    'content'    => $post->post_content,
                    'excerpt'    => $post->post_excerpt,
                    'slug'       => $post->post_name,
                    'faq'        => (string) get_post_meta($id, '_seo_agent_faq', true),
                    'related'    => (string) get_post_meta($id, '_seo_agent_related', true),
                    default      => isset(self::POST_KEYS[self::provider()][$field])
                        ? (string) get_post_meta($id, self::POST_KEYS[self::provider()][$field], true)
                        : '',
                };

            case 'term':
                if ($field === 'term_description') {
                    return (string) term_description($id);
                }
                if ($field === 'faq') {
                    return (string) get_term_meta($id, '_seo_agent_faq', true);
                }
                if (self::provider() === 'yoast' && isset(self::YOAST_TERM_KEYS[$field])) {
                    $term = get_term($id);
                    $meta = get_option('wpseo_taxonomy_meta', []);
                    return $term && !is_wp_error($term) ? (string) ($meta[$term->taxonomy][$id][self::YOAST_TERM_KEYS[$field]] ?? '') : '';
                }
                $key = self::TERM_KEYS[self::provider()][$field] ?? null;
                return $key ? (string) get_term_meta($id, $key, true) : '';

            case 'attachment':
                return $field === 'alt_text' ? (string) get_post_meta($id, '_wp_attachment_image_alt', true) : '';
        }
        return '';
    }

    /**
     * @param bool $restoring true when writing back an original value (undo). Original HTML is
     *                        restored verbatim; new AI-written HTML always passes through kses.
     */
    public static function set(string $type, int $id, string $field, string $value, bool $restoring = false): bool
    {
        switch ($type) {
            case 'post':
                $core = ['post_title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'slug' => 'post_name'];
                if (isset($core[$field])) {
                    // wp_update_post stores a revision, so content edits are also undoable from the WP editor.
                    // WordPress keeps _wp_old_slug and 301-redirects the previous URL automatically on slug changes.
                    $restoring ? kses_remove_filters() : kses_init_filters();
                    $r = wp_update_post(['ID' => $id, $core[$field] => wp_slash($value)], true);
                    kses_init();
                    return !is_wp_error($r);
                }
                if ($field === 'faq' || $field === 'related') {
                    return self::set_meta('post', $id, '_seo_agent_' . $field, $value);
                }
                $key = self::POST_KEYS[self::provider()][$field] ?? null;
                return $key ? self::set_meta('post', $id, $key, $value) : false;

            case 'term':
                $term = get_term($id);
                if (!$term || is_wp_error($term)) {
                    return false;
                }
                if ($field === 'term_description') {
                    $restoring ? kses_remove_filters() : kses_init_filters();
                    $r = wp_update_term($id, $term->taxonomy, ['description' => wp_slash($value)]);
                    kses_init();
                    return !is_wp_error($r);
                }
                if ($field === 'faq') {
                    return self::set_meta('term', $id, '_seo_agent_faq', $value);
                }
                if (self::provider() === 'yoast' && isset(self::YOAST_TERM_KEYS[$field])) {
                    $meta = get_option('wpseo_taxonomy_meta', []);
                    $meta[$term->taxonomy][$id][self::YOAST_TERM_KEYS[$field]] = $value;
                    update_option('wpseo_taxonomy_meta', $meta);
                    return true;
                }
                $key = self::TERM_KEYS[self::provider()][$field] ?? null;
                return $key ? self::set_meta('term', $id, $key, $value) : false;

            case 'attachment':
                return $field === 'alt_text' && self::set_meta('post', $id, '_wp_attachment_image_alt', $value);
        }
        return false;
    }

    private static function set_meta(string $kind, int $id, string $key, string $value): bool
    {
        if ($kind === 'term') {
            $value === '' ? delete_term_meta($id, $key) : update_term_meta($id, $key, wp_slash($value));
        } else {
            $value === '' ? delete_post_meta($id, $key) : update_post_meta($id, $key, wp_slash($value));
        }
        return true;
    }

    public static function url(string $type, int $id): string
    {
        return match ($type) {
            'post'       => (string) get_permalink($id),
            'term'       => (string) (is_wp_error($l = get_term_link($id)) ? '' : $l),
            'attachment' => (string) wp_get_attachment_url($id),
            default      => '',
        };
    }

    /** Language code of a post or term (WPML / Polylang aware). */
    public static function language(string $type, int $id): string
    {
        if (function_exists('pll_get_post_language') && $type === 'post') {
            $l = pll_get_post_language($id, 'locale');
            if ($l) {
                return $l;
            }
        }
        if (function_exists('pll_get_term_language') && $type === 'term') {
            $l = pll_get_term_language($id, 'locale');
            if ($l) {
                return $l;
            }
        }
        if (has_filter('wpml_element_language_details')) {
            $element_type = $type === 'post' ? 'post_' . get_post_type($id) : 'tax_' . (get_term($id)->taxonomy ?? 'category');
            $d = apply_filters('wpml_element_language_details', null, ['element_id' => $id, 'element_type' => $element_type]);
            if (is_object($d) && !empty($d->language_code)) {
                return (string) $d->language_code;
            }
        }
        return get_locale();
    }

    /** Resolve a public URL back to a post or term. */
    public static function object_for_url(string $url): ?array
    {
        $pid = url_to_postid($url);
        if ($pid) {
            return ['type' => 'post', 'id' => $pid];
        }
        if (function_exists('wc_get_page_id') && untrailingslashit($url) === untrailingslashit(home_url('/'))) {
            $front = (int) get_option('page_on_front');
            return $front ? ['type' => 'post', 'id' => $front] : null;
        }
        $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        if ($path === '') {
            return null;
        }
        $slug = basename($path);
        foreach ((array) Settings::get('taxonomies', []) as $tax) {
            $term = get_term_by('slug', $slug, $tax);
            if ($term && untrailingslashit((string) get_term_link($term)) === untrailingslashit(strtok($url, '?'))) {
                return ['type' => 'term', 'id' => (int) $term->term_id];
            }
        }
        return null;
    }
}
