<?php

namespace SEOAgentApp;

/**
 * Queries over stored search-performance data, per site.
 */
final class Metrics
{
    /** Search Console data lags ~3 days. */
    public const LAG_DAYS = 3;

    public static function window(int $site, string $url, int $days, int $offset): array
    {
        $end = gmdate('Y-m-d', time() - (self::LAG_DAYS + $offset) * 86400);
        $start = gmdate('Y-m-d', strtotime($end . ' UTC') - ($days - 1) * 86400);
        $source = self::source($site);
        $sql = 'SELECT SUM(clicks) clicks, SUM(impressions) impressions,
                       SUM(position*impressions)/NULLIF(SUM(impressions),0) position, COUNT(DISTINCT day) days
                FROM page_metrics WHERE site_id=? AND source=? AND day BETWEEN ? AND ?';
        $args = [$site, $source, $start, $end];
        if ($url !== '') {
            $sql .= ' AND url=?';
            $args[] = Text::normalizeUrl($url);
        }
        $r = Db::one($sql, $args) ?? [];
        $clicks = (int) ($r['clicks'] ?? 0);
        $impr = (int) ($r['impressions'] ?? 0);
        return [
            'start' => $start, 'end' => $end, 'days' => (int) ($r['days'] ?? 0),
            'clicks' => $clicks, 'impressions' => $impr,
            'ctr' => $impr ? round($clicks / $impr, 4) : 0,
            'position' => isset($r['position']) ? round((float) $r['position'], 1) : null,
        ];
    }

    public static function source(int $site): string
    {
        return Db::value("SELECT 1 FROM page_metrics WHERE site_id=? AND source='gsc' LIMIT 1", [$site]) ? 'gsc' : 'bing';
    }

    public static function queriesFor(int $site, string $url, int $limit = 25): array
    {
        return Db::all('SELECT query, clicks, impressions, ROUND(position,1) position FROM queries WHERE site_id=? AND url=? ORDER BY impressions DESC LIMIT ?',
            [$site, Text::normalizeUrl($url), $limit]);
    }

    /** Pages ranked by optimisation opportunity (impressions × CTR gap, striking distance). */
    public static function opportunities(int $site, int $limit = 20): array
    {
        $rows = Db::all('SELECT url, SUM(clicks) clicks, SUM(impressions) impressions,
                                SUM(position*impressions)/NULLIF(SUM(impressions),0) position
                         FROM queries WHERE site_id=? GROUP BY url HAVING SUM(impressions) >= 50', [$site]);
        foreach ($rows as &$r) {
            $pos = (float) $r['position'];
            $ctr = $r['impressions'] ? $r['clicks'] / $r['impressions'] : 0;
            $gap = max(0, self::expectedCtr($pos) - $ctr);
            $r['score'] = round($r['impressions'] * ($gap + 0.02) * (($pos >= 3 && $pos <= 20) ? 1.0 : 0.3), 2);
        }
        usort($rows, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($rows, 0, $limit);
    }

    public static function expectedCtr(float $pos): float
    {
        $curve = [1 => .28, 2 => .16, 3 => .11, 4 => .08, 5 => .06, 6 => .05, 7 => .04, 8 => .03, 9 => .025, 10 => .02];
        $p = max(1, (int) round($pos));
        return $curve[$p] ?? max(0.003, 0.02 * (10 / $p));
    }
}
