<?php

namespace SEOAgentApp\Sources;

use SEOAgentApp\App;
use SEOAgentApp\Http;

/**
 * PageSpeed Insights: Lighthouse scores + real-user Core Web Vitals.
 */
final class PageSpeed
{
    public function analyze(string $url, string $strategy = 'mobile'): ?array
    {
        $q = http_build_query(array_filter(['url' => $url, 'strategy' => $strategy, 'key' => App::setting('pagespeed_api_key')]))
            . '&category=performance&category=seo&category=accessibility';
        $r = Http::json('GET', 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $q, null, [], 120);
        if ($r['status'] !== 200) {
            return null;
        }
        $lh = $r['data']['lighthouseResult'] ?? [];
        $f = $r['data']['loadingExperience']['metrics'] ?? [];
        $failed = [];
        foreach ($lh['audits'] ?? [] as $id => $a) {
            if (isset($a['score']) && $a['score'] !== null && $a['score'] < 0.9 && in_array($a['scoreDisplayMode'] ?? '', ['numeric', 'binary', 'metricSavings'], true)) {
                $failed[] = $a['title'] ?? $id;
            }
        }
        $score = static fn ($k) => isset($lh['categories'][$k]['score']) ? (int) round($lh['categories'][$k]['score'] * 100) : null;
        return [
            'url' => $url, 'performance' => $score('performance'), 'seo' => $score('seo'), 'accessibility' => $score('accessibility'),
            'lcp_ms' => $f['LARGEST_CONTENTFUL_PAINT_MS']['percentile'] ?? null,
            'inp_ms' => $f['INTERACTION_TO_NEXT_PAINT']['percentile'] ?? null,
            'cls' => isset($f['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile']) ? $f['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] / 100 : null,
            'failed_audits' => array_slice($failed, 0, 10),
        ];
    }
}
