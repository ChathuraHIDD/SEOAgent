<?php

namespace SEOAgent\Agents;

use SEOAgent\Insights;
use SEOAgent\Llm;
use SEOAgent\Log;
use SEOAgent\Settings;
use SEOAgent\Sources\DataForSeo;
use SEOAgent\Text;

/**
 * Weekly competitive intelligence:
 *  1. Rank tracking: where we and competitors rank for the keywords that matter (DataForSEO, optional).
 *  2. Competitor crawl: titles, headings, depth and schema of competitor pages; detects new pages.
 *     Polite: honours robots.txt, identifies itself, rate-limits requests.
 *  3. Analysis: Claude turns the data into concrete opportunities and weaknesses to exploit.
 */
final class CompetitorAnalyst
{
    public const AGENT = 'competitors';
    private const MAX_TRACKED_KEYWORDS = 50;
    private const UA = 'Mozilla/5.0 (compatible; SEO-Agent-Research/1.0; polite crawler)';

    private array $robots = [];

    public function run(): void
    {
        $this->track_rankings();
        $new_pages = $this->crawl_competitors();
        $this->analyse($new_pages);
    }

    // ---- 1. rank tracking --------------------------------------------------------

    public function tracked_keywords(): array
    {
        global $wpdb;
        $kws = Settings::lines('seed_keywords');
        $kws = array_merge($kws, $wpdb->get_col(
            "SELECT query FROM {$wpdb->prefix}seo_agent_queries GROUP BY query ORDER BY SUM(impressions) DESC LIMIT 40"
        ));
        foreach ((array) get_option('seo_agent_keyword_map', []) as $list) {
            $kws = array_merge($kws, array_slice((array) $list, 0, 1));
        }
        return array_slice(array_values(array_unique(array_map('mb_strtolower', array_filter($kws)))), 0, self::MAX_TRACKED_KEYWORDS);
    }

    private function track_rankings(): void
    {
        $api = new DataForSeo();
        if (!$api->configured()) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'seo_agent_rankings';
        $today = gmdate('Y-m-d');
        $features = [];
        $n = 0;
        foreach ($this->tracked_keywords() as $kw) {
            try {
                $serp = $api->serp($kw, 20);
            } catch (\Throwable $e) {
                Log::warn(self::AGENT, "SERP fetch failed for \"$kw\": " . $e->getMessage());
                continue;
            }
            $wpdb->delete($table, ['keyword' => $kw, 'day' => $today]);
            foreach ($serp['organic'] as $r) {
                $wpdb->insert($table, ['day' => $today, 'keyword' => $kw, 'domain' => $r['domain'], 'url' => $r['url'], 'position' => $r['position']]);
            }
            $features[$kw] = $serp['features'];
            $n++;
        }
        update_option('seo_agent_serp_features', $features, false);
        Log::info(self::AGENT, "Tracked rankings for $n keyword(s).");
    }

    // ---- 2. competitor crawl ---------------------------------------------------------

    /** @return array new competitor pages discovered this run */
    private function crawl_competitors(): array
    {
        $domains = Settings::competitor_domains();
        if (!$domains) {
            return [];
        }
        global $wpdb;
        $table = $wpdb->prefix . 'seo_agent_competitor_pages';
        $budget = (int) Settings::get('max_competitor_pages', 60);
        $per_domain = max(5, (int) floor($budget / count($domains)));
        $new = [];

        foreach ($domains as $domain) {
            // Ranking URLs first (most relevant), then sitemap URLs that are new or changed.
            $urls = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT url FROM {$wpdb->prefix}seo_agent_rankings WHERE domain=%s AND day >= %s ORDER BY position ASC LIMIT %d",
                $domain, gmdate('Y-m-d', time() - 14 * DAY_IN_SECONDS), $per_domain
            ));
            $lastmods = [];
            foreach ($this->sitemap_urls($domain, 500) as $u => $lm) {
                $lastmods[$u] = $lm;
            }
            $known = $wpdb->get_results($wpdb->prepare("SELECT url, lastmod FROM $table WHERE domain=%s", $domain), OBJECT_K);
            foreach ($lastmods as $u => $lm) {
                if (count($urls) >= $per_domain) {
                    break;
                }
                if (!isset($known[$u]) || ($lm !== '' && $known[$u]->lastmod !== $lm)) {
                    $urls[] = $u;
                }
            }

            foreach (array_slice(array_unique($urls), 0, $per_domain) as $url) {
                $page = $this->fetch_page($url);
                if (!$page) {
                    continue;
                }
                $now = current_time('mysql', true);
                $is_new = !isset($known[$url]);
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO $table (domain, url, title, meta_description, h1, headings, word_count, schema_types, lastmod, first_seen, last_crawled)
                     VALUES (%s,%s,%s,%s,%s,%s,%d,%s,%s,%s,%s)
                     ON DUPLICATE KEY UPDATE title=VALUES(title), meta_description=VALUES(meta_description), h1=VALUES(h1),
                       headings=VALUES(headings), word_count=VALUES(word_count), schema_types=VALUES(schema_types),
                       lastmod=VALUES(lastmod), last_crawled=VALUES(last_crawled)",
                    $domain, mb_substr($url, 0, 700), $page['title'], $page['meta_description'], $page['h1'], $page['headings'],
                    $page['word_count'], $page['schema_types'], $lastmods[$url] ?? '', $now, $now
                ));
                if ($is_new && !empty($known)) {
                    $new[] = ['domain' => $domain, 'url' => $url, 'title' => $page['title'], 'h1' => $page['h1']];
                }
                usleep(750000); // be polite
            }
        }
        Log::info(self::AGENT, sprintf('Crawled competitors; %d new competitor page(s) found.', count($new)));
        return $new;
    }

    /** @return array<string,string> url => lastmod */
    private function sitemap_urls(string $domain, int $limit): array
    {
        $base = 'https://' . $domain;
        $robots = $this->robots_txt($domain);
        $maps = [];
        if (preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $robots['raw'], $m)) {
            $maps = $m[1];
        }
        if (!$maps) {
            $maps = [$base . '/sitemap.xml', $base . '/sitemap_index.xml'];
        }
        $out = [];
        $visited = 0;
        while ($maps && $visited < 8 && count($out) < $limit) {
            $map = array_shift($maps);
            $visited++;
            $res = wp_remote_get($map, ['timeout' => 20, 'headers' => ['User-Agent' => self::UA]]);
            if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
                continue;
            }
            $xml = wp_remote_retrieve_body($res);
            if (str_contains($xml, '<sitemapindex')) {
                preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $xml, $mm);
                // Prefer product / category / collection sitemaps.
                usort($mm[1], static fn ($a, $b) => (int) !preg_match('/product|categor|collection|page/i', $a) <=> (int) !preg_match('/product|categor|collection|page/i', $b));
                $maps = array_merge($maps, array_slice($mm[1], 0, 6));
                continue;
            }
            preg_match_all('#<url>(.*?)</url>#is', $xml, $entries);
            foreach ($entries[1] as $e) {
                if (preg_match('#<loc>\s*([^<\s]+)\s*</loc>#i', $e, $loc)) {
                    $lm = preg_match('#<lastmod>\s*([^<\s]+)#i', $e, $l) ? $l[1] : '';
                    $out[html_entity_decode($loc[1])] = $lm;
                }
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        arsort($out); // most recently modified first
        return $out;
    }

    private function robots_txt(string $domain): array
    {
        if (isset($this->robots[$domain])) {
            return $this->robots[$domain];
        }
        $res = wp_remote_get('https://' . $domain . '/robots.txt', ['timeout' => 15, 'headers' => ['User-Agent' => self::UA]]);
        $raw = is_wp_error($res) ? '' : (string) wp_remote_retrieve_body($res);
        // Collect Disallow rules from the "User-agent: *" group.
        $disallow = [];
        $in_star = false;
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $m)) {
                $in_star = trim($m[1]) === '*';
            } elseif ($in_star && preg_match('/^Disallow:\s*(\S*)/i', $line, $m) && $m[1] !== '') {
                $disallow[] = $m[1];
            }
        }
        return $this->robots[$domain] = ['raw' => $raw, 'disallow' => $disallow];
    }

    private function allowed(string $url): bool
    {
        $host = preg_replace('#^www\.#', '', (string) wp_parse_url($url, PHP_URL_HOST));
        $path = (string) wp_parse_url($url, PHP_URL_PATH) ?: '/';
        foreach ($this->robots_txt($host)['disallow'] as $rule) {
            $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')) . '#';
            if (preg_match($re, $path)) {
                return false;
            }
        }
        return true;
    }

    private function fetch_page(string $url): ?array
    {
        if (!$this->allowed($url)) {
            return null;
        }
        $res = wp_remote_get($url, ['timeout' => 25, 'headers' => ['User-Agent' => self::UA], 'limit_response_size' => 3 * MB_IN_BYTES]);
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            return null;
        }
        $html = wp_remote_retrieve_body($res);
        $get = static fn (string $re) => preg_match($re, $html, $m) ? trim(html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES, 'UTF-8')) : '';

        preg_match_all('#<h([23])[^>]*>(.*?)</h\1>#is', $html, $hs, PREG_SET_ORDER);
        $headings = [];
        foreach (array_slice($hs, 0, 40) as $h) {
            $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($h[2]), ENT_QUOTES, 'UTF-8')));
            if ($t !== '') {
                $headings[] = 'H' . $h[1] . ': ' . $t;
            }
        }
        preg_match_all('/"@type"\s*:\s*"([^"]+)"/', $html, $types);
        $body = preg_match('#<main[^>]*>(.*?)</main>#is', $html, $mm) ? $mm[1] : $html;

        return [
            'title'            => mb_substr($get('#<title[^>]*>(.*?)</title>#is'), 0, 500),
            'meta_description' => mb_substr($get('#<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)#i'), 0, 1000),
            'h1'               => mb_substr($get('#<h1[^>]*>(.*?)</h1>#is'), 0, 500),
            'headings'         => implode("\n", $headings),
            'word_count'       => Text::words($body),
            'schema_types'     => mb_substr(implode(',', array_unique($types[1])), 0, 500),
        ];
    }

    // ---- 3. analysis -------------------------------------------------------------------

    private function analyse(array $new_pages): void
    {
        $llm = new Llm();
        if (!$llm->available()) {
            return;
        }
        global $wpdb;
        $own = Settings::site_domain();
        $p = $wpdb->prefix . 'seo_agent_';
        $latest = $wpdb->get_var("SELECT MAX(day) FROM {$p}rankings");

        $gaps = $latest ? $wpdb->get_results($wpdb->prepare(
            "SELECT r.keyword, r.domain, r.position, r.url,
                    (SELECT MIN(o.position) FROM {$p}rankings o WHERE o.keyword=r.keyword AND o.day=r.day AND o.domain=%s) our_position
             FROM {$p}rankings r WHERE r.day=%s AND r.domain <> %s AND r.position <= 10
             ORDER BY r.keyword, r.position LIMIT 300",
            $own, $latest, $own
        ), ARRAY_A) : [];

        $profiles = [];
        foreach (Settings::competitor_domains() as $d) {
            $profiles[$d] = $wpdb->get_results($wpdb->prepare(
                "SELECT url, title, h1, word_count, schema_types FROM {$p}competitor_pages WHERE domain=%s ORDER BY last_crawled DESC LIMIT 25",
                $d
            ), ARRAY_A);
        }
        if (!$gaps && !$profiles) {
            return;
        }

        $our_pages = array_map(static fn ($post) => ['title' => $post->post_title, 'url' => get_permalink($post), 'type' => $post->post_type],
            get_posts(['post_type' => (array) Settings::get('post_types'), 'post_status' => 'publish', 'posts_per_page' => 80, 'orderby' => 'modified']));

        $prompt = "Analyse our competitive position in organic search.\n\n"
            . "SERP SNAPSHOT (top-10 competitors per keyword, with our_position; null = we are not in the top 20):\n" . wp_json_encode($gaps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "SERP FEATURES PER KEYWORD:\n" . wp_json_encode(get_option('seo_agent_serp_features', []), JSON_UNESCAPED_UNICODE) . "\n\n"
            . "COMPETITOR PAGE PROFILES:\n" . wp_json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "NEW COMPETITOR PAGES THIS WEEK:\n" . wp_json_encode($new_pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "OUR PAGES:\n" . wp_json_encode($our_pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "Identify: (a) competitor weaknesses we can exploit (thin pages, weak titles, missing schema, poor intent match), "
            . "(b) keywords where competitors outrank us and the specific reason, (c) what competitors' new pages reveal about their strategy, "
            . "(d) for each of our existing pages that should target a keyword, the keywords to map to it. Be specific and actionable.";

        $out = $llm->json('competitor_analysis', $prompt, [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'insights' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'kind'     => ['type' => 'string', 'enum' => ['competitor_weakness', 'ranking_gap', 'competitor_move', 'serp_feature']],
                        'title'    => ['type' => 'string'],
                        'detail'   => ['type' => 'string'],
                        'priority' => ['type' => 'integer', 'description' => '1 (highest) to 5'],
                    ],
                    'required' => ['kind', 'title', 'detail', 'priority'],
                    'additionalProperties' => false,
                ]],
                'keyword_map' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'url'      => ['type' => 'string'],
                        'keywords' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['url', 'keywords'],
                    'additionalProperties' => false,
                ]],
            ],
            'required' => ['summary', 'insights', 'keyword_map'],
            'additionalProperties' => false,
        ], 'high', 32000);

        if (!$out) {
            return;
        }
        foreach ($out['insights'] as $i) {
            Insights::add($i['kind'], $i['title'], $i['detail'], (int) $i['priority']);
        }
        KeywordMap::merge($out['keyword_map']);
        Log::info(self::AGENT, 'Competitor analysis: ' . Text::truncate($out['summary'], 500));
    }
}
