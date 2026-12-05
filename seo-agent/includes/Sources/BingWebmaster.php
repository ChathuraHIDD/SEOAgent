<?php

namespace SEOAgent\Sources;

use SEOAgent\Settings;

/**
 * Bing Webmaster Tools API (API key from Bing Webmaster > Settings > API access).
 * Bing data also matters for ChatGPT Search and other AI engines that use Bing's index.
 */
final class BingWebmaster
{
    private const BASE = 'https://ssl.bing.com/webmaster/api.svc/json/';

    public function configured(): bool
    {
        return Settings::get('bing_api_key') !== '';
    }

    private function get(string $method, array $args = []): array
    {
        $url = add_query_arg(array_merge($args, [
            'siteUrl' => home_url('/'),
            'apikey'  => Settings::get('bing_api_key'),
        ]), self::BASE . $method);
        $res = wp_remote_get($url, ['timeout' => 60]);
        if (is_wp_error($res)) {
            throw new \RuntimeException('Bing request failed: ' . $res->get_error_message());
        }
        $code = wp_remote_retrieve_response_code($res);
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if ($code >= 400 || !is_array($data)) {
            throw new \RuntimeException("Bing HTTP $code: " . mb_substr(wp_remote_retrieve_body($res), 0, 300));
        }
        return $data['d'] ?? [];
    }

    /** Daily stats per page: [day, url, clicks, impressions, position]. */
    public function page_stats(): array
    {
        $out = [];
        foreach ($this->get('GetPageStats') as $r) {
            $out[] = [
                'day'         => self::date($r['Date'] ?? ''),
                'url'         => (string) ($r['Query'] ?? ''),
                'clicks'      => (int) ($r['Clicks'] ?? 0),
                'impressions' => (int) ($r['Impressions'] ?? 0),
                'position'    => (float) ($r['AvgImpressionPosition'] ?? 0),
            ];
        }
        return $out;
    }

    /** Query stats (site level, recent period). */
    public function query_stats(): array
    {
        $out = [];
        foreach ($this->get('GetQueryStats') as $r) {
            $out[] = [
                'query'       => (string) ($r['Query'] ?? ''),
                'clicks'      => (int) ($r['Clicks'] ?? 0),
                'impressions' => (int) ($r['Impressions'] ?? 0),
                'position'    => (float) ($r['AvgImpressionPosition'] ?? 0),
            ];
        }
        return $out;
    }

    public function submit_urls(array $urls): void
    {
        wp_remote_post(self::BASE . 'SubmitUrlBatch?apikey=' . rawurlencode((string) Settings::get('bing_api_key')), [
            'timeout' => 30,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode(['siteUrl' => home_url('/'), 'urlList' => array_values($urls)]),
        ]);
    }

    /** Bing returns dates as "/Date(1700000000000)/". */
    private static function date(string $v): string
    {
        return preg_match('/(\d{10,})/', $v, $m) ? gmdate('Y-m-d', (int) ((int) $m[1] / 1000)) : gmdate('Y-m-d');
    }
}
