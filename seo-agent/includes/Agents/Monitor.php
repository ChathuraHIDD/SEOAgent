<?php

namespace SEOAgent\Agents;

use SEOAgent\Issues;
use SEOAgent\Log;
use SEOAgent\Metrics;
use SEOAgent\Settings;
use SEOAgent\Sources\BingWebmaster;
use SEOAgent\Sources\GoogleSearchConsole;

/**
 * Continuous monitoring: imports Google + Bing performance data and detects ranking drops.
 * Dropped pages are queued for the Optimizer with top priority.
 */
final class Monitor
{
    public const AGENT = 'monitor';

    public function run(): void
    {
        $this->import_gsc();
        $this->import_bing();
        $this->detect_drops();
    }

    private function import_gsc(): void
    {
        $gsc = new GoogleSearchConsole();
        if (!$gsc->configured()) {
            return;
        }
        global $wpdb;
        $end = gmdate('Y-m-d', time() - Metrics::LAG_DAYS * DAY_IN_SECONDS);
        $first_run = !$wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}seo_agent_page_metrics WHERE source='gsc' LIMIT 1");
        $start = gmdate('Y-m-d', strtotime($end . ' UTC') - ($first_run ? 120 : 10) * DAY_IN_SECONDS);

        try {
            $rows = $gsc->search_analytics($start, $end, ['date', 'page'], 200000);
            $this->store_page_rows('gsc', array_map(static fn ($r) => [
                'day' => $r['keys'][0], 'url' => $r['keys'][1], 'clicks' => $r['clicks'],
                'impressions' => $r['impressions'], 'position' => $r['position'],
            ], $rows));

            $qstart = gmdate('Y-m-d', strtotime($end . ' UTC') - 27 * DAY_IN_SECONDS);
            $qrows = $gsc->search_analytics($qstart, $end, ['page', 'query'], 50000);
            $this->replace_queries('gsc', $qrows);

            Log::info(self::AGENT, sprintf('Imported %d page-days and %d query rows from Search Console.', count($rows), count($qrows)));
        } catch (\Throwable $e) {
            Log::error(self::AGENT, 'Search Console import failed: ' . $e->getMessage());
        }
    }

    private function import_bing(): void
    {
        $bing = new BingWebmaster();
        if (!$bing->configured()) {
            return;
        }
        try {
            $rows = $bing->page_stats();
            $this->store_page_rows('bing', $rows);
            Log::info(self::AGENT, sprintf('Imported %d page rows from Bing.', count($rows)));
        } catch (\Throwable $e) {
            Log::error(self::AGENT, 'Bing import failed: ' . $e->getMessage());
        }
    }

    private function store_page_rows(string $source, array $rows): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'seo_agent_page_metrics';
        foreach (array_chunk($rows, 500) as $chunk) {
            $values = [];
            foreach ($chunk as $r) {
                $values[] = $wpdb->prepare('(%s,%s,%s,%d,%d,%f)', $r['day'], $source, Metrics::normalize($r['url']),
                    (int) $r['clicks'], (int) $r['impressions'], (float) $r['position']);
            }
            $wpdb->query("INSERT INTO $table (day, source, url, clicks, impressions, position) VALUES " . implode(',', $values)
                . ' ON DUPLICATE KEY UPDATE clicks=VALUES(clicks), impressions=VALUES(impressions), position=VALUES(position)');
        }
    }

    private function replace_queries(string $source, array $rows): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'seo_agent_queries';
        $wpdb->delete($table, ['source' => $source]);
        $today = gmdate('Y-m-d');
        foreach (array_chunk($rows, 500) as $chunk) {
            $values = [];
            foreach ($chunk as $r) {
                $values[] = $wpdb->prepare('(%s,%s,%s,%d,%d,%f,%s)', $source, Metrics::normalize($r['keys'][0]),
                    mb_substr($r['keys'][1], 0, 500), (int) $r['clicks'], (int) $r['impressions'], (float) $r['position'], $today);
            }
            $wpdb->query("INSERT INTO $table (source, url, query, clicks, impressions, position, snapshot) VALUES " . implode(',', $values));
        }
    }

    /**
     * A page "dropped" when its last 7 days fell well below its previous 28-day pace,
     * after adjusting for the site-wide trend (so seasonality doesn't trigger alarms).
     */
    private function detect_drops(): void
    {
        global $wpdb;
        $source = Metrics::primary_source();
        $recent_site = Metrics::window('', 7, 0);
        $prior_site = Metrics::window('', 28, 7);
        if ($prior_site['clicks'] < 50) {
            return; // not enough data yet
        }
        $site_ratio = ($recent_site['clicks'] / 7) / max(1e-9, $prior_site['clicks'] / 28);

        $since = gmdate('Y-m-d', time() - 45 * DAY_IN_SECONDS);
        $urls = $wpdb->get_col($wpdb->prepare(
            "SELECT url FROM {$wpdb->prefix}seo_agent_page_metrics WHERE source=%s AND day >= %s
             GROUP BY url HAVING SUM(clicks) >= 40 ORDER BY SUM(clicks) DESC LIMIT 300",
            $source, $since
        ));

        $priority = [];
        foreach ($urls as $url) {
            $recent = Metrics::window($url, 7, 0);
            $prior = Metrics::window($url, 28, 7);
            $expected = ($prior['clicks'] / 28) * 7 * $site_ratio;
            if ($expected < 10) {
                continue;
            }
            $drop = 1 - $recent['clicks'] / $expected;
            $pos_change = ($recent['position'] ?? 0) - ($prior['position'] ?? 0);
            if ($drop >= 0.35 || ($pos_change >= 3 && $drop >= 0.15)) {
                $priority[] = $url;
                Issues::open('url', 0, $url, 'ranking_drop', $drop >= 0.6 ? 'high' : 'medium', sprintf(
                    'Clicks %d vs %.0f expected (-%d%%), avg position %s → %s',
                    $recent['clicks'], $expected, round($drop * 100), $prior['position'] ?? '–', $recent['position'] ?? '–'
                ));
            } else {
                Issues::resolve_url($url, 'ranking_drop');
            }
        }

        update_option('seo_agent_priority_urls', array_slice($priority, 0, 30), false);
        if ($priority) {
            Log::warn(self::AGENT, count($priority) . ' page(s) lost traffic beyond the site trend; queued for corrective optimisation.');
        }

        // Site-wide alarm: notify the owner once per week at most.
        if ($site_ratio < 0.6 && !get_transient('seo_agent_site_drop_alert')) {
            set_transient('seo_agent_site_drop_alert', 1, WEEK_IN_SECONDS);
            $msg = sprintf("Organic clicks over the last 7 days are %d%% below the previous 28-day pace.\n\nThe agent is investigating; review the SEO Agent dashboard: %s",
                round((1 - $site_ratio) * 100), admin_url('admin.php?page=seo-agent'));
            wp_mail(get_option('admin_email'), '[SEO Agent] Site-wide organic traffic drop', $msg);
            Log::warn(self::AGENT, 'Site-wide traffic drop detected; owner notified.');
        }
    }
}
