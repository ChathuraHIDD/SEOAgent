<?php

namespace SEOAgent\Sources;

use SEOAgent\Settings;

/**
 * DataForSEO (optional, pay-as-you-go): live Google SERPs for rank tracking of the site
 * and its competitors, plus keyword discovery with search volume and intent.
 * Without it the agent still works from Search Console data and competitor crawling.
 */
final class DataForSeo
{
    private const BASE = 'https://api.dataforseo.com/v3/';

    public function configured(): bool
    {
        return Settings::get('dataforseo_login') !== '' && Settings::get('dataforseo_password') !== '';
    }

    private function post(string $endpoint, array $tasks): array
    {
        $res = wp_remote_post(self::BASE . $endpoint, [
            'timeout' => 120,
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode(Settings::get('dataforseo_login') . ':' . Settings::get('dataforseo_password')),
                'Content-Type'  => 'application/json',
            ],
            'body' => wp_json_encode($tasks),
        ]);
        if (is_wp_error($res)) {
            throw new \RuntimeException('DataForSEO request failed: ' . $res->get_error_message());
        }
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (($data['status_code'] ?? 0) !== 20000) {
            throw new \RuntimeException('DataForSEO error: ' . ($data['status_message'] ?? 'unknown'));
        }
        return $data['tasks'] ?? [];
    }

    private function base_task(): array
    {
        return [
            'location_code' => (int) Settings::get('dataforseo_location', 2840),
            'language_code' => (string) Settings::get('dataforseo_language', 'en'),
        ];
    }

    /** Top-$depth organic results for a keyword: [[position, domain, url, title], ...]. */
    public function serp(string $keyword, int $depth = 20): array
    {
        $tasks = $this->post('serp/google/organic/live/advanced', [
            $this->base_task() + ['keyword' => $keyword, 'depth' => $depth],
        ]);
        $items = $tasks[0]['result'][0]['items'] ?? [];
        $out = [];
        $features = [];
        foreach ($items as $it) {
            if (($it['type'] ?? '') === 'organic') {
                $out[] = [
                    'position' => (int) $it['rank_group'],
                    'domain'   => preg_replace('#^www\.#', '', strtolower((string) ($it['domain'] ?? ''))),
                    'url'      => (string) ($it['url'] ?? ''),
                    'title'    => (string) ($it['title'] ?? ''),
                ];
            } elseif (!empty($it['type'])) {
                $features[] = $it['type']; // ai_overview, people_also_ask, featured_snippet, shopping …
            }
        }
        return ['organic' => $out, 'features' => array_values(array_unique($features))];
    }

    /** Keyword ideas with volume, CPC, competition and intent. */
    public function keyword_suggestions(string $seed, int $limit = 50): array
    {
        $tasks = $this->post('dataforseo_labs/google/keyword_suggestions/live', [
            $this->base_task() + ['keyword' => $seed, 'limit' => $limit, 'include_seed_keyword' => true],
        ]);
        $out = [];
        foreach (($tasks[0]['result'][0]['items'] ?? []) as $it) {
            $out[] = [
                'keyword'     => (string) $it['keyword'],
                'volume'      => (int) ($it['keyword_info']['search_volume'] ?? 0),
                'cpc'         => (float) ($it['keyword_info']['cpc'] ?? 0),
                'competition' => (float) ($it['keyword_info']['competition'] ?? 0),
                'trend'       => $it['keyword_info']['monthly_searches'][0]['search_volume'] ?? null,
                'intent'      => (string) ($it['search_intent_info']['main_intent'] ?? ''),
                'difficulty'  => (int) ($it['keyword_properties']['keyword_difficulty'] ?? 0),
            ];
        }
        return $out;
    }
}
