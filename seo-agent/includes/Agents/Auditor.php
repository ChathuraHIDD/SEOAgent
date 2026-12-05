<?php

namespace SEOAgent\Agents;

use SEOAgent\Issues;
use SEOAgent\Log;
use SEOAgent\SeoFields;
use SEOAgent\Settings;
use SEOAgent\Sources\GoogleSearchConsole;
use SEOAgent\Text;

/**
 * Technical SEO audit, processed in small batches so it never overloads the server.
 * A full pass over the site completes over several runs; site-wide checks
 * (duplicates, orphans, sitemap, robots, indexing) run when a pass completes.
 */
final class Auditor
{
    public const AGENT = 'auditor';
    private const BATCH = 40;
    private const EXTERNAL_LINK_CHECKS = 40;

    private int $external_checked = 0;

    public function run(): void
    {
        $this->site_checks();

        global $wpdb;
        $cursor = (int) get_option('seo_agent_audit_cursor', 0);
        $types = (array) Settings::get('post_types');
        $in = implode(',', array_fill(0, count($types), '%s'));
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ($in) AND ID > %d ORDER BY ID ASC LIMIT %d",
            array_merge($types, [$cursor, self::BATCH])
        )));

        if (!$ids) {
            $this->complete_pass();
            update_option('seo_agent_audit_cursor', 0, false);
            return;
        }

        foreach ($ids as $id) {
            $this->audit_post((int) $id);
        }
        update_option('seo_agent_audit_cursor', max($ids), false);
        Log::info(self::AGENT, sprintf('Audited %d pages (up to ID %d).', count($ids), max($ids)));
    }

    private function audit_post(int $id): void
    {
        $post = get_post($id);
        if (!$post) {
            return;
        }
        $url = (string) get_permalink($id);
        $html = $post->post_content;

        // --- Database-level checks ------------------------------------------------
        $this->flag('post', $id, $url, 'missing_meta_description', 'medium',
            SeoFields::get('post', $id, 'meta_description') === '', 'No custom meta description.');
        $this->flag('post', $id, $url, 'missing_seo_title', 'low',
            SeoFields::get('post', $id, 'seo_title') === '', 'No custom SEO title.');

        $words = Text::words($html . ' ' . $post->post_excerpt);
        $this->flag('post', $id, $url, 'thin_content', $post->post_type === 'product' ? 'medium' : 'low',
            $words < ($post->post_type === 'product' ? 120 : 300), "Only $words words of content.");

        $missing_alt = $this->images_missing_alt($post);
        $this->flag('post', $id, $url, 'images_missing_alt', 'medium', $missing_alt > 0, "$missing_alt image(s) without alt text.");

        update_post_meta($id, '_seo_agent_simhash', (string) Text::simhash($html));
        update_post_meta($id, '_seo_agent_outlinks', $this->internal_links($html));

        // Broken links inside the content.
        $broken = $this->broken_links($html);
        $this->flag('post', $id, $url, 'broken_links', 'high', (bool) $broken, 'Broken: ' . implode(', ', array_slice($broken, 0, 10)));

        // --- Rendered-page checks (what search engines actually see) -------------
        $res = wp_remote_get($url, ['timeout' => 20, 'redirection' => 0, 'headers' => ['User-Agent' => 'SEO-Agent-Audit/1.0']]);
        if (is_wp_error($res)) {
            return; // loopback blocked on this host – DB checks still ran
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $this->flag('post', $id, $url, 'bad_status', 'high', $code >= 400 || ($code >= 300 && $code < 400),
            "Published URL returns HTTP $code.");
        if ($code !== 200) {
            return;
        }
        $body = wp_remote_retrieve_body($res);
        $robots_header = (string) wp_remote_retrieve_header($res, 'x-robots-tag');

        $noindex = (bool) preg_match('/<meta[^>]+name=["\']robots["\'][^>]+content=["\'][^"\']*noindex/i', $body)
            || stripos($robots_header, 'noindex') !== false;
        $this->flag('post', $id, $url, 'noindex', 'high', $noindex, 'Page is published but set to noindex.');

        $canonical = preg_match('/<link[^>]+rel=["\']canonical["\'][^>]*href=["\']([^"\']+)/i', $body, $m) ? html_entity_decode($m[1]) : '';
        $this->flag('post', $id, $url, 'missing_canonical', 'low', $canonical === '', 'No canonical tag.');
        $this->flag('post', $id, $url, 'canonical_mismatch', 'medium',
            $canonical !== '' && untrailingslashit(strtok($canonical, '?')) !== untrailingslashit(strtok($url, '?')),
            "Canonical points elsewhere: $canonical");

        $h1 = preg_match_all('/<h1[\s>]/i', $body);
        $this->flag('post', $id, $url, 'h1_count', 'medium', $h1 !== 1, "Page has $h1 H1 headings (expected 1).");

        $title = preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m) ? trim(html_entity_decode(wp_strip_all_tags($m[1]))) : '';
        update_post_meta($id, '_seo_agent_rendered_title', $title);
        $tl = mb_strlen($title);
        $this->flag('post', $id, $url, 'title_length', 'low', $tl < 20 || $tl > 65, "Title is $tl characters.");

        $has_schema = stripos($body, 'application/ld+json') !== false;
        $this->flag('post', $id, $url, 'no_structured_data', 'low', !$has_schema, 'No JSON-LD structured data found.');

        $this->flag('post', $id, $url, 'no_viewport', 'high', stripos($body, 'name="viewport"') === false && stripos($body, "name='viewport'") === false,
            'No mobile viewport meta tag.');
    }

    private function flag(string $type, int $id, string $url, string $issue, string $severity, bool $present, string $details): void
    {
        $present ? Issues::open($type, $id, $url, $issue, $severity, $details) : Issues::resolve($type, $id, $issue);
    }

    private function images_missing_alt(\WP_Post $post): int
    {
        $missing = 0;
        $ids = [];
        if ($thumb = get_post_thumbnail_id($post)) {
            $ids[] = $thumb;
        }
        if ($post->post_type === 'product') {
            $ids = array_merge($ids, array_filter(array_map('intval', explode(',', (string) get_post_meta($post->ID, '_product_image_gallery', true)))));
        }
        if (preg_match_all('/wp-image-(\d+)/', $post->post_content, $m)) {
            $ids = array_merge($ids, array_map('intval', $m[1]));
        }
        foreach (array_unique($ids) as $aid) {
            if (trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true)) === '') {
                $missing++;
            }
        }
        // Inline <img> tags with empty alt that aren't WP attachments.
        if (preg_match_all('/<img\b(?![^>]*wp-image-)[^>]*>/i', $post->post_content, $imgs)) {
            foreach ($imgs[0] as $img) {
                if (!preg_match('/\balt=["\'][^"\']+["\']/i', $img)) {
                    $missing++;
                }
            }
        }
        return $missing;
    }

    /** @return int[] internal post IDs linked from this content */
    private function internal_links(string $html): array
    {
        $out = [];
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        if (preg_match_all('/<a\s[^>]*href=["\']([^"\'#]+)/i', $html, $m)) {
            foreach ($m[1] as $href) {
                $h = wp_parse_url($href, PHP_URL_HOST);
                if ($h === null || $h === $host) {
                    $pid = url_to_postid($h === null ? home_url($href) : $href);
                    if ($pid) {
                        $out[] = $pid;
                    }
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** @return string[] broken URLs */
    private function broken_links(string $html): array
    {
        $broken = [];
        if (!preg_match_all('/<a\s[^>]*href=["\'](https?:\/\/[^"\'#\s]+)/i', $html, $m)) {
            return [];
        }
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        foreach (array_unique($m[1]) as $href) {
            $cache_key = 'seo_agent_link_' . md5($href);
            $status = get_transient($cache_key);
            if ($status === false) {
                $internal = wp_parse_url($href, PHP_URL_HOST) === $host;
                if (!$internal && $this->external_checked >= self::EXTERNAL_LINK_CHECKS) {
                    continue;
                }
                $this->external_checked += $internal ? 0 : 1;
                $res = wp_remote_head($href, ['timeout' => 10, 'redirection' => 3, 'headers' => ['User-Agent' => 'Mozilla/5.0 (compatible; SEO-Agent-LinkCheck/1.0)']]);
                $status = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
                if ($status === 405 || $status === 403) { // some servers reject HEAD
                    $res = wp_remote_get($href, ['timeout' => 10, 'redirection' => 3, 'limit_response_size' => 2048]);
                    $status = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
                }
                set_transient($cache_key, $status, $status >= 200 && $status < 400 ? WEEK_IN_SECONDS : DAY_IN_SECONDS);
            }
            if ((int) $status === 404 || (int) $status === 410 || ((int) $status >= 500)) {
                $broken[] = $href;
            }
        }
        return $broken;
    }

    // ---- once per full pass -------------------------------------------------------

    private function complete_pass(): void
    {
        $this->duplicates();
        $this->orphans();
        $this->index_coverage();
        update_option('seo_agent_audit_completed', time(), false);
        Log::info(self::AGENT, 'Full audit pass completed.');
    }

    private function duplicates(): void
    {
        global $wpdb;
        // Near-duplicate content (SimHash Hamming distance ≤ 3, ignoring very short pages).
        $rows = $wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key='_seo_agent_simhash' AND meta_value <> '0'", ARRAY_A);
        $buckets = [];
        foreach ($rows as $r) {
            $h = (int) $r['meta_value'];
            for ($band = 0; $band < 4; $band++) {
                $buckets[$band . ':' . (($h >> ($band * 16)) & 0xFFFF)][] = [(int) $r['post_id'], $h];
            }
        }
        $dupes = [];
        foreach ($buckets as $items) {
            $n = count($items);
            if ($n < 2 || $n > 50) {
                continue;
            }
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($items[$i][0] !== $items[$j][0] && Text::hamming($items[$i][1], $items[$j][1]) <= 3) {
                        $dupes[$items[$i][0]][] = $items[$j][0];
                        $dupes[$items[$j][0]][] = $items[$i][0];
                    }
                }
            }
        }
        foreach ($rows as $r) {
            $pid = (int) $r['post_id'];
            if (Text::words(get_post_field('post_content', $pid)) < 80) {
                Issues::resolve('post', $pid, 'duplicate_content');
                continue;
            }
            $this->flag('post', $pid, (string) get_permalink($pid), 'duplicate_content', 'medium', isset($dupes[$pid]),
                'Near-duplicate of post(s): ' . implode(', ', array_unique($dupes[$pid] ?? [])));
        }

        // Duplicate rendered <title>s.
        $titles = $wpdb->get_results("SELECT meta_value t, GROUP_CONCAT(post_id) ids FROM {$wpdb->postmeta}
            WHERE meta_key='_seo_agent_rendered_title' AND meta_value <> '' GROUP BY meta_value HAVING COUNT(*) > 1", ARRAY_A);
        $dupe_title_ids = [];
        foreach ($titles as $t) {
            foreach (explode(',', $t['ids']) as $pid) {
                $dupe_title_ids[(int) $pid] = $t['ids'];
            }
        }
        foreach ($wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_seo_agent_rendered_title'") as $pid) {
            $pid = (int) $pid;
            $this->flag('post', $pid, (string) get_permalink($pid), 'duplicate_title', 'medium', isset($dupe_title_ids[$pid]),
                'Same <title> as posts: ' . ($dupe_title_ids[$pid] ?? ''));
        }
    }

    private function orphans(): void
    {
        global $wpdb;
        $inbound = [];
        foreach ($wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key='_seo_agent_outlinks'", ARRAY_A) as $r) {
            foreach ((array) maybe_unserialize($r['meta_value']) as $target) {
                $inbound[(int) $target] = ($inbound[(int) $target] ?? 0) + 1;
            }
        }
        foreach ($wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key='_seo_agent_related'", ARRAY_A) as $r) {
            foreach ((array) json_decode($r['meta_value'], true) as $target) {
                $inbound[(int) $target] = ($inbound[(int) $target] ?? 0) + 1;
            }
        }
        $front = (int) get_option('page_on_front');
        foreach ($wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_seo_agent_simhash'") as $pid) {
            $pid = (int) $pid;
            // Products are linked from category archives, so only flag posts/pages for orphans.
            $orphan = $pid !== $front && get_post_type($pid) !== 'product' && empty($inbound[$pid]);
            $this->flag('post', $pid, (string) get_permalink($pid), 'orphan_page', 'low', $orphan, 'No internal links point to this page from content.');
        }
    }

    /** Ask Google which important pages are not indexed (URL Inspection API, small daily sample). */
    private function index_coverage(): void
    {
        $gsc = new GoogleSearchConsole();
        if (!$gsc->configured()) {
            return;
        }
        $ids = get_posts([
            'post_type' => (array) Settings::get('post_types'), 'post_status' => 'publish',
            'posts_per_page' => 25, 'orderby' => 'modified', 'order' => 'DESC', 'fields' => 'ids',
        ]);
        foreach ($ids as $id) {
            try {
                $r = $gsc->inspect((string) get_permalink($id));
            } catch (\Throwable $e) {
                Log::warn(self::AGENT, 'URL inspection failed: ' . $e->getMessage());
                return;
            }
            $verdict = $r['verdict'] ?? '';
            $this->flag('post', (int) $id, (string) get_permalink($id), 'not_indexed', 'high',
                $verdict !== '' && $verdict !== 'PASS',
                trim(($r['coverageState'] ?? '') . ' ' . ($r['indexingState'] ?? '') . ' ' . ($r['robotsTxtState'] ?? '')));
        }
    }

    // ---- site-wide checks ---------------------------------------------------------

    private function site_checks(): void
    {
        if (get_transient('seo_agent_site_checks')) {
            return;
        }
        set_transient('seo_agent_site_checks', 1, DAY_IN_SECONDS);
        $home = home_url('/');

        $this->flag('site', 1, $home, 'search_engines_discouraged', 'high', !get_option('blog_public'),
            'Settings › Reading › "Discourage search engines" is ON. The site will not be indexed.');
        $this->flag('site', 1, $home, 'not_https', 'high', !str_starts_with($home, 'https://'), 'Site is not served over HTTPS.');

        $robots = wp_remote_get(home_url('/robots.txt'), ['timeout' => 15]);
        $robots_body = is_wp_error($robots) ? '' : wp_remote_retrieve_body($robots);
        $this->flag('site', 1, $home, 'robots_blocks_all', 'high',
            (bool) preg_match('/User-agent:\s*\*\s*[\r\n]+(?:[^\r\n]*[\r\n]+)*?Disallow:\s*\/\s*$/mi', $robots_body),
            'robots.txt disallows the whole site for all crawlers.');

        $sitemap = $this->sitemap_url();
        $res = wp_remote_get($sitemap, ['timeout' => 20]);
        $ok = !is_wp_error($res) && wp_remote_retrieve_response_code($res) === 200 && str_contains(wp_remote_retrieve_body($res), '<');
        $this->flag('site', 1, $home, 'sitemap_unreachable', 'high', !$ok, "XML sitemap not reachable at $sitemap");

        $gsc = new GoogleSearchConsole();
        if ($ok && $gsc->configured()) {
            try {
                $known = array_column($gsc->sitemaps(), 'path');
                if (!in_array($sitemap, $known, true)) {
                    $gsc->submit_sitemap($sitemap);
                    Log::info(self::AGENT, "Submitted sitemap $sitemap to Search Console.");
                }
            } catch (\Throwable $e) {
                Log::warn(self::AGENT, 'Sitemap submission failed: ' . $e->getMessage());
            }
        }
    }

    public function sitemap_url(): string
    {
        return match (SeoFields::provider()) {
            'yoast', 'rankmath' => home_url('/sitemap_index.xml'),
            'seopress'          => home_url('/sitemaps.xml'),
            'aioseo'            => home_url('/sitemap.xml'),
            default             => home_url('/wp-sitemap.xml'),
        };
    }
}
