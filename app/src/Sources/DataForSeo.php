<?php

namespace SEOAgentApp\Sources;

use SEOAgentApp\App;
use SEOAgentApp\Http;

/**
 * DataForSEO (optional, pay-as-you-go): live Google SERPs and keyword ideas.
 */
final class DataForSeo
{
    public function __construct(private int $location = 2840, private string $language = 'en')
    {
    }

    public static function configured(): bool
    {
        return App::setting('dataforseo_login') !== '' && App::setting('dataforseo_password') !== '';
    }

    private function post(string $endpoint, array $task): array
    {
        $r = Http::json('POST', 'https://api.dataforseo.com/v3/' . $endpoint,
            [$task + ['location_code' => $this->location, 'language_code' => $this->language]],
            ['Authorization' => 'Basic ' . base64_encode(App::setting('dataforseo_login') . ':' . App::setting('dataforseo_password'))], 120);
        if (($r['data']['status_code'] ?? 0) !== 20000) {
            throw new \RuntimeException('DataForSEO: ' . ($r['data']['status_message'] ?? 'HTTP ' . $r['status']));
        }
        return $r['data']['tasks'][0]['result'][0] ?? [];
    }

    public function serp(string $keyword, int $depth = 20): array
    {
        $res = $this->post('serp/google/organic/live/advanced', ['keyword' => $keyword, 'depth' => $depth]);
        $organic = [];
        $features = [];
        foreach ($res['items'] ?? [] as $it) {
            if (($it['type'] ?? '') === 'organic') {
                $organic[] = ['position' => (int) $it['rank_group'], 'domain' => preg_replace('#^www\.#', '', strtolower((string) $it['domain'])),
                    'url' => (string) $it['url'], 'title' => (string) ($it['title'] ?? '')];
            } elseif (!empty($it['type'])) {
                $features[] = $it['type'];
            }
        }
        return ['organic' => $organic, 'features' => array_values(array_unique($features))];
    }

    public function keywordIdeas(string $seed, int $limit = 50): array
    {
        $res = $this->post('dataforseo_labs/google/keyword_suggestions/live', ['keyword' => $seed, 'limit' => $limit, 'include_seed_keyword' => true]);
        return array_map(static fn ($it) => [
            'keyword' => (string) $it['keyword'],
            'volume' => (int) ($it['keyword_info']['search_volume'] ?? 0),
            'cpc' => (float) ($it['keyword_info']['cpc'] ?? 0),
            'competition' => (float) ($it['keyword_info']['competition'] ?? 0),
            'intent' => (string) ($it['search_intent_info']['main_intent'] ?? ''),
            'difficulty' => (int) ($it['keyword_properties']['keyword_difficulty'] ?? 0),
        ], $res['items'] ?? []);
    }
}
