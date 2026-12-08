<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\Db;
use SEOAgentApp\Issues;
use SEOAgentApp\Log;
use SEOAgentApp\Metrics;
use SEOAgentApp\Site;
use SEOAgentApp\Sources\Bing;
use SEOAgentApp\Sources\SearchConsole;
use SEOAgentApp\Text;

/**
 * Imports Google + Bing performance and detects pages losing traffic beyond the site trend.
 */
final class Monitor
{
    public const AGENT = 'monitor';

    public function __construct(private Site $site)
    {
    }

    public function run(): void
    {
        $this->importGoogle();
        $this->importBing();
        $this->detectDrops();
    }

    private function importGoogle(): void
    {
        $sid = $this->site->id();
        $gsc = new SearchConsole((string) $this->site->config('gsc_property'));
        if (!$gsc->configured()) {
            return;
        }
        $end = gmdate('Y-m-d', time() - Metrics::LAG_DAYS * 86400);
        $first = !Db::value("SELECT 1 FROM page_metrics WHERE site_id=? AND source='gsc' LIMIT 1", [$sid]);
        $start = gmdate('Y-m-d', strtotime("$end UTC") - ($first ? 120 : 10) * 86400);
        try {
            $rows = $gsc->searchAnalytics($start, $end, ['date', 'page'], 300000);
            $this->storePages('gsc', array_map(static fn ($r) => ['day' => $r['keys'][0], 'url' => $r['keys'][1],
                'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'position' => $r['position']], $rows));
            $q = $gsc->searchAnalytics(gmdate('Y-m-d', strtotime("$end UTC") - 27 * 86400), $end, ['page', 'query'], 50000);
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            Db::exec("DELETE FROM queries WHERE site_id=? AND source='gsc'", [$sid]);
            $st = $pdo->prepare("INSERT INTO queries(site_id, source, url, query, clicks, impressions, position) VALUES(?,?,?,?,?,?,?)");
            foreach ($q as $r) {
                $st->execute([$sid, 'gsc', Text::normalizeUrl($r['keys'][0]), mb_substr($r['keys'][1], 0, 500), (int) $r['clicks'], (int) $r['impressions'], (float) $r['position']]);
            }
            $pdo->commit();
            Log::info($sid, self::AGENT, sprintf('Imported %d page-days and %d queries from Google Search Console.', count($rows), count($q)));
        } catch (\Throwable $e) {
            if (Db::pdo()->inTransaction()) {
                Db::pdo()->rollBack();
            }
            Log::error($sid, self::AGENT, 'Search Console import failed: ' . $e->getMessage());
        }
    }

    private function importBing(): void
    {
        $bing = new Bing($this->site->baseUrl() . '/');
        if (!$bing->configured()) {
            return;
        }
        try {
            $rows = $bing->pageStats();
            $this->storePages('bing', $rows);
            Log::info($this->site->id(), self::AGENT, sprintf('Imported %d rows from Bing.', count($rows)));
        } catch (\Throwable $e) {
            Log::warn($this->site->id(), self::AGENT, 'Bing import: ' . $e->getMessage());
        }
    }

    private function storePages(string $source, array $rows): void
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT INTO page_metrics(site_id, day, source, url, clicks, impressions, position) VALUES(?,?,?,?,?,?,?)
            ON CONFLICT(site_id, day, source, url) DO UPDATE SET clicks=excluded.clicks, impressions=excluded.impressions, position=excluded.position');
        foreach ($rows as $r) {
            $st->execute([$this->site->id(), $r['day'], $source, Text::normalizeUrl($r['url']), (int) $r['clicks'], (int) $r['impressions'], (float) $r['position']]);
        }
        $pdo->commit();
    }

    private function detectDrops(): void
    {
        $sid = $this->site->id();
        $recentSite = Metrics::window($sid, '', 7, 0);
        $priorSite = Metrics::window($sid, '', 28, 7);
        if ($priorSite['clicks'] < 50) {
            return;
        }
        $ratio = ($recentSite['clicks'] / 7) / max(1e-9, $priorSite['clicks'] / 28);
        $urls = array_column(Db::all('SELECT url FROM page_metrics WHERE site_id=? AND source=? AND day >= ? GROUP BY url HAVING SUM(clicks) >= 40 ORDER BY SUM(clicks) DESC LIMIT 300',
            [$sid, Metrics::source($sid), gmdate('Y-m-d', time() - 45 * 86400)]), 'url');
        $priority = [];
        foreach ($urls as $url) {
            $recent = Metrics::window($sid, $url, 7, 0);
            $prior = Metrics::window($sid, $url, 28, 7);
            $expected = ($prior['clicks'] / 28) * 7 * $ratio;
            if ($expected < 10) {
                continue;
            }
            $drop = 1 - $recent['clicks'] / $expected;
            $posWorse = ($recent['position'] ?? 0) - ($prior['position'] ?? 0);
            $dropped = $drop >= 0.35 || ($posWorse >= 3 && $drop >= 0.15);
            if ($dropped) {
                $priority[] = $url;
            }
            Issues::set($sid, $url, 'ranking_drop', $drop >= 0.6 ? 'high' : 'medium', $dropped, sprintf(
                'Clicks %d vs %.0f expected (-%d%%), position %s → %s', $recent['clicks'], $expected, round($drop * 100), $prior['position'] ?? '–', $recent['position'] ?? '–'));
        }
        Db::exec('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', ['priority_' . $sid, json_encode($priority)]);
        if ($priority) {
            Log::warn($sid, self::AGENT, count($priority) . ' page(s) lost traffic beyond the site trend; queued for corrective optimisation.');
        }
        if ($ratio < 0.6) {
            Issues::insight($sid, 'alert', 'Site-wide organic traffic drop', sprintf('Clicks over the last 7 days are %d%% below the previous 28-day pace. Check for algorithm updates, outages, indexing problems or tracking changes.', round((1 - $ratio) * 100)), 1);
        }
    }
}
