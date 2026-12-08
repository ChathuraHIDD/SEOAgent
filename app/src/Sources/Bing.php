<?php

namespace SEOAgentApp\Sources;

use SEOAgentApp\App;
use SEOAgentApp\Http;

/**
 * Bing Webmaster Tools API (one key covers every site in the Bing account).
 * Bing's index also powers ChatGPT Search and Copilot.
 */
final class Bing
{
    private const BASE = 'https://ssl.bing.com/webmaster/api.svc/json/';

    public function __construct(private string $siteUrl)
    {
    }

    public function configured(): bool
    {
        return (string) App::setting('bing_api_key') !== '';
    }

    private function get(string $method): array
    {
        $r = Http::json('GET', self::BASE . $method . '?' . http_build_query(['siteUrl' => $this->siteUrl, 'apikey' => App::setting('bing_api_key')]));
        if ($r['status'] !== 200 || !is_array($r['data'])) {
            throw new \RuntimeException('Bing: HTTP ' . $r['status'] . ' ' . mb_substr($r['body'], 0, 200));
        }
        return $r['data']['d'] ?? [];
    }

    public function pageStats(): array
    {
        return array_map(static fn ($r) => [
            'day' => self::date($r['Date'] ?? ''), 'url' => (string) ($r['Query'] ?? ''),
            'clicks' => (int) ($r['Clicks'] ?? 0), 'impressions' => (int) ($r['Impressions'] ?? 0),
            'position' => (float) ($r['AvgImpressionPosition'] ?? 0),
        ], $this->get('GetPageStats'));
    }

    public function submitUrls(array $urls): void
    {
        Http::json('POST', self::BASE . 'SubmitUrlBatch?apikey=' . rawurlencode((string) App::setting('bing_api_key')),
            ['siteUrl' => $this->siteUrl, 'urlList' => array_values(array_slice($urls, 0, 500))]);
    }

    private static function date(string $v): string
    {
        return preg_match('/(\d{10,})/', $v, $m) ? gmdate('Y-m-d', (int) ((int) $m[1] / 1000)) : gmdate('Y-m-d');
    }
}
