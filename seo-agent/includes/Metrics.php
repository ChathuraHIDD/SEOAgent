<?php

namespace SEOAgent;

/**
 * Queries over the stored search-performance data.
 */
final class Metrics
{
    /** GSC data lags ~3 days; windows end this many days ago. */
    public const LAG_DAYS = 3;

    /**
     * Aggregate metrics for a URL (or the whole site when $url is '') over a window
     * of $days days that ends $offset days before the newest complete day.
     */
    public static function window(string $url, int $days, int $offset): array
    {
        global $wpdb;
        $end = gmdate('Y-m-d', time() - (self::LAG_DAYS + $offset) * DAY_IN_SECONDS);
        $start = gmdate('Y-m-d', strtotime($end . ' UTC') - ($days - 1) * DAY_IN_SECONDS);
        $source = self::primary_source();

        $where = $wpdb->prepare('source=%s AND day BETWEEN %s AND %s', $source, $start, $end);
        if ($url !== '') {
            $where .= $wpdb->prepare(' AND url=%s', self::normalize($url));
        }
        $row = $wpdb->get_row(
            "SELECT SUM(clicks) clicks, SUM(impressions) impressions,
                    SUM(position*impressions)/NULLIF(SUM(impressions),0) position, COUNT(DISTINCT day) days
             FROM {$wpdb->prefix}seo_agent_page_metrics WHERE $where",
            ARRAY_A
        );
        $clicks = (int) ($row['clicks'] ?? 0);
        $impr = (int) ($row['impressions'] ?? 0);
        return [
            'start'       => $start,
            'end'         => $end,
            'days'        => (int) ($row['days'] ?? 0),
            'clicks'      => $clicks,
            'impressions' => $impr,
            'ctr'         => $impr ? round($clicks / $impr, 4) : 0,
            'position'    => $row['position'] !== null ? round((float) $row['position'], 1) : null,
        ];
    }

    public static function primary_source(): string
    {
        return Settings::get('gsc_service_account') ? 'gsc' : 'bing';
    }

    public static function normalize(string $url): string
    {
        $url = strtok($url, '#');
        return mb_substr(strtolower(rtrim((string) $url, '/')), 0, 700);
    }

    /** Top queries for a URL from the latest snapshot. */
    public static function queries_for(string $url, int $limit = 25): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT query, clicks, impressions, position FROM {$wpdb->prefix}seo_agent_queries
             WHERE url=%s ORDER BY impressions DESC LIMIT %d",
            self::normalize($url), $limit
        ), ARRAY_A);
    }

    /**
     * Pages ranked by optimisation opportunity:
     * many impressions, position 3–20 (page 1 bottom / page 2) and/or CTR below the expected curve.
     */
    public static function opportunities(int $limit = 20): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT url, SUM(clicks) clicks, SUM(impressions) impressions,
                    SUM(position*impressions)/NULLIF(SUM(impressions),0) position
             FROM {$wpdb->prefix}seo_agent_queries GROUP BY url HAVING impressions >= 50",
            ARRAY_A
        );
        foreach ($rows as &$r) {
            $pos = (float) $r['position'];
            $ctr = $r['impressions'] ? $r['clicks'] / $r['impressions'] : 0;
            $expected = self::expected_ctr($pos);
            $ctr_gap = max(0, $expected - $ctr);
            $striking = ($pos >= 3 && $pos <= 20) ? 1.0 : 0.3;
            $r['ctr'] = round($ctr, 4);
            $r['expected_ctr'] = round($expected, 4);
            $r['score'] = round($r['impressions'] * ($ctr_gap + 0.02) * $striking, 2);
        }
        usort($rows, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($rows, 0, $limit);
    }

    /** Rough organic CTR curve by position (industry averages). */
    public static function expected_ctr(float $pos): float
    {
        $curve = [1 => .28, 2 => .16, 3 => .11, 4 => .08, 5 => .06, 6 => .05, 7 => .04, 8 => .03, 9 => .025, 10 => .02];
        $p = max(1, (int) round($pos));
        return $curve[$p] ?? max(0.003, 0.02 * (10 / $p));
    }
}
