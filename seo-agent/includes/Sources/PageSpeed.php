<?php

namespace SEOAgent\Sources;

use SEOAgent\Settings;

/**
 * PageSpeed Insights API: Lighthouse lab data + Chrome UX Report field data (Core Web Vitals).
 */
final class PageSpeed
{
    public function analyze(string $url, string $strategy = 'mobile'): ?array
    {
        $args = ['url' => $url, 'strategy' => $strategy];
        foreach (['performance', 'seo', 'accessibility', 'best-practices'] as $cat) {
            $args['category'][] = $cat;
        }
        if ($key = Settings::get('pagespeed_api_key')) {
            $args['key'] = $key;
        }
        $query = http_build_query(array_diff_key($args, ['category' => 1]));
        foreach ($args['category'] as $cat) {
            $query .= '&category=' . rawurlencode($cat);
        }
        $res = wp_remote_get('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $query, ['timeout' => 120]);
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            return null;
        }
        $d = json_decode(wp_remote_retrieve_body($res), true);
        $lh = $d['lighthouseResult'] ?? [];
        $field = $d['loadingExperience']['metrics'] ?? [];

        $failed = [];
        foreach (($lh['audits'] ?? []) as $id => $audit) {
            if (isset($audit['score']) && $audit['score'] !== null && $audit['score'] < 0.9
                && in_array($audit['scoreDisplayMode'] ?? '', ['numeric', 'binary', 'metricSavings'], true)) {
                $failed[] = ['id' => $id, 'title' => $audit['title'] ?? $id, 'display' => $audit['displayValue'] ?? ''];
            }
        }

        return [
            'url'           => $url,
            'strategy'      => $strategy,
            'performance'   => isset($lh['categories']['performance']['score']) ? (int) round($lh['categories']['performance']['score'] * 100) : null,
            'seo'           => isset($lh['categories']['seo']['score']) ? (int) round($lh['categories']['seo']['score'] * 100) : null,
            'accessibility' => isset($lh['categories']['accessibility']['score']) ? (int) round($lh['categories']['accessibility']['score'] * 100) : null,
            'lcp_ms'        => $field['LARGEST_CONTENTFUL_PAINT_MS']['percentile'] ?? null,
            'inp_ms'        => $field['INTERACTION_TO_NEXT_PAINT']['percentile'] ?? null,
            'cls'           => isset($field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile']) ? $field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] / 100 : null,
            'field_verdict' => $d['loadingExperience']['overall_category'] ?? null,
            'failed_audits' => array_slice($failed, 0, 15),
        ];
    }
}
