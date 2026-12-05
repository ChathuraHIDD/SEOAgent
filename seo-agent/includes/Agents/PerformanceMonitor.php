<?php

namespace SEOAgent\Agents;

use SEOAgent\Issues;
use SEOAgent\Log;
use SEOAgent\Settings;
use SEOAgent\Sources\PageSpeed;

/**
 * Weekly loading-speed and mobile check (Core Web Vitals) on the most important templates:
 * the home page plus the top pages by clicks (which covers product, collection and article templates).
 */
final class PerformanceMonitor
{
    public const AGENT = 'performance';

    public function run(): void
    {
        global $wpdb;
        $urls = [home_url('/')];
        $top = $wpdb->get_col($wpdb->prepare(
            "SELECT url FROM {$wpdb->prefix}seo_agent_page_metrics WHERE day >= %s GROUP BY url ORDER BY SUM(clicks) DESC LIMIT 6",
            gmdate('Y-m-d', time() - 30 * DAY_IN_SECONDS)
        ));
        $urls = array_values(array_unique(array_merge($urls, $top)));
        if (count($urls) < 4) {
            foreach (get_posts(['post_type' => (array) Settings::get('post_types'), 'post_status' => 'publish', 'posts_per_page' => 4, 'fields' => 'ids']) as $id) {
                $urls[] = (string) get_permalink($id);
            }
            $urls = array_values(array_unique($urls));
        }

        $psi = new PageSpeed();
        $results = [];
        foreach (array_slice($urls, 0, 7) as $url) {
            $r = $psi->analyze($url, 'mobile');
            if (!$r) {
                continue;
            }
            $results[] = $r;
            $problems = [];
            if ($r['performance'] !== null && $r['performance'] < 50) {
                $problems[] = "mobile performance score {$r['performance']}/100";
            }
            if ($r['lcp_ms'] !== null && $r['lcp_ms'] > 2500) {
                $problems[] = 'LCP ' . round($r['lcp_ms'] / 1000, 1) . 's (> 2.5s)';
            }
            if ($r['inp_ms'] !== null && $r['inp_ms'] > 200) {
                $problems[] = "INP {$r['inp_ms']}ms (> 200ms)";
            }
            if ($r['cls'] !== null && $r['cls'] > 0.1) {
                $problems[] = "CLS {$r['cls']} (> 0.1)";
            }
            $details = implode('; ', $problems) . ($r['failed_audits'] ? '. Fix: ' . implode(', ', array_column(array_slice($r['failed_audits'], 0, 6), 'title')) : '');
            $problems
                ? Issues::open('url', 0, $url, 'slow_page', $r['performance'] !== null && $r['performance'] < 30 ? 'high' : 'medium', $details)
                : Issues::resolve_url($url, 'slow_page');
            sleep(1);
        }
        update_option('seo_agent_pagespeed', ['checked' => time(), 'results' => $results], false);
        Log::info(self::AGENT, sprintf('Checked Core Web Vitals for %d page(s).', count($results)));
    }
}
