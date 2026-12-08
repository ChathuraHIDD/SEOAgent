<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\Db;
use SEOAgentApp\Issues;
use SEOAgentApp\Log;
use SEOAgentApp\Site;
use SEOAgentApp\Sources\PageSpeed;

/**
 * Weekly Core Web Vitals check on the home page and the most visited templates.
 */
final class Performance
{
    public const AGENT = 'performance';

    public function __construct(private Site $site)
    {
    }

    public function run(): void
    {
        $sid = $this->site->id();
        $urls = [$this->site->baseUrl() . '/'];
        foreach (Db::all('SELECT url FROM page_metrics WHERE site_id=? AND day>=? GROUP BY url ORDER BY SUM(clicks) DESC LIMIT 5', [$sid, gmdate('Y-m-d', time() - 30 * 86400)]) as $r) {
            $urls[] = $r['url'];
        }
        foreach (Db::all("SELECT url FROM pages WHERE site_id=? AND status_code=200 GROUP BY ref_type LIMIT 4", [$sid]) as $r) {
            $urls[] = $r['url']; // one of each template (product, collection, page, post)
        }
        $psi = new PageSpeed();
        $results = [];
        foreach (array_slice(array_values(array_unique($urls)), 0, 7) as $url) {
            $r = $psi->analyze($url);
            if (!$r) {
                continue;
            }
            $results[] = $r;
            $problems = [];
            if ($r['performance'] !== null && $r['performance'] < 50) {
                $problems[] = "mobile performance {$r['performance']}/100";
            }
            if ($r['lcp_ms'] !== null && $r['lcp_ms'] > 2500) {
                $problems[] = 'LCP ' . round($r['lcp_ms'] / 1000, 1) . 's';
            }
            if ($r['inp_ms'] !== null && $r['inp_ms'] > 200) {
                $problems[] = "INP {$r['inp_ms']}ms";
            }
            if ($r['cls'] !== null && $r['cls'] > 0.1) {
                $problems[] = "CLS {$r['cls']}";
            }
            Issues::set($sid, $url, 'slow_page', ($r['performance'] ?? 100) < 30 ? 'high' : 'medium', (bool) $problems,
                implode('; ', $problems) . ($r['failed_audits'] ? '. Fix: ' . implode(', ', array_slice($r['failed_audits'], 0, 6)) : ''));
            sleep(1);
        }
        Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', ['psi_' . $sid, json_encode($results)]);
        Log::info($sid, self::AGENT, 'Checked page speed for ' . count($results) . ' page(s).');
    }
}
