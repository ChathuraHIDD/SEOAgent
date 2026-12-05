<?php

namespace SEOAgent\Sources;

use SEOAgent\Settings;

/**
 * Google Search Console API via a service account (no OAuth screen needed).
 *
 * Setup: create a service account in Google Cloud, enable the "Google Search Console API",
 * download its JSON key, and add the service account e-mail as a user (Full) of the
 * property in Search Console.
 */
final class GoogleSearchConsole
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters';

    public function configured(): bool
    {
        return $this->credentials() !== null && Settings::get('gsc_site_url') !== '';
    }

    private function credentials(): ?array
    {
        $json = json_decode((string) Settings::get('gsc_service_account'), true);
        return (is_array($json) && !empty($json['client_email']) && !empty($json['private_key'])) ? $json : null;
    }

    private function token(): string
    {
        $cached = get_transient('seo_agent_gsc_token');
        if ($cached) {
            return $cached;
        }
        $c = $this->credentials();
        if (!$c) {
            throw new \RuntimeException('Search Console service account is not configured.');
        }
        $now = time();
        $b64 = static fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $b64(wp_json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(wp_json_encode([
            'iss'   => $c['client_email'],
            'scope' => self::SCOPE,
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $sig, $c['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the Google JWT – check the service account private key.');
        }
        $res = wp_remote_post('https://oauth2.googleapis.com/token', [
            'timeout' => 30,
            'body'    => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $unsigned . '.' . $b64($sig),
            ],
        ]);
        $body = json_decode(wp_remote_retrieve_body($res), true);
        if (empty($body['access_token'])) {
            throw new \RuntimeException('Google token exchange failed: ' . wp_remote_retrieve_body($res));
        }
        set_transient('seo_agent_gsc_token', $body['access_token'], (int) $body['expires_in'] - 120);
        return $body['access_token'];
    }

    private function request(string $method, string $url, ?array $body = null): array
    {
        $res = wp_remote_request($url, [
            'method'  => $method,
            'timeout' => 60,
            'headers' => ['Authorization' => 'Bearer ' . $this->token(), 'Content-Type' => 'application/json'],
            'body'    => $body !== null ? wp_json_encode($body) : null,
        ]);
        if (is_wp_error($res)) {
            throw new \RuntimeException('Search Console request failed: ' . $res->get_error_message());
        }
        $code = wp_remote_retrieve_response_code($res);
        $data = json_decode(wp_remote_retrieve_body($res), true) ?: [];
        if ($code >= 400) {
            throw new \RuntimeException("Search Console HTTP $code: " . ($data['error']['message'] ?? 'unknown error'));
        }
        return $data;
    }

    private function site(): string
    {
        return rawurlencode((string) Settings::get('gsc_site_url'));
    }

    /**
     * Search analytics rows. $dimensions e.g. ['date','page'] or ['page','query'].
     * Pages through results automatically.
     */
    public function search_analytics(string $start, string $end, array $dimensions, int $max_rows = 50000): array
    {
        $rows = [];
        $start_row = 0;
        do {
            $data = $this->request('POST', "https://www.googleapis.com/webmasters/v3/sites/{$this->site()}/searchAnalytics/query", [
                'startDate'  => $start,
                'endDate'    => $end,
                'dimensions' => $dimensions,
                'rowLimit'   => 25000,
                'startRow'   => $start_row,
                'type'       => 'web',
            ]);
            $batch = $data['rows'] ?? [];
            $rows = array_merge($rows, $batch);
            $start_row += 25000;
        } while (count($batch) === 25000 && count($rows) < $max_rows);
        return $rows;
    }

    /** URL Inspection API: index status for one URL. */
    public function inspect(string $url): array
    {
        $data = $this->request('POST', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
            'inspectionUrl' => $url,
            'siteUrl'       => (string) Settings::get('gsc_site_url'),
        ]);
        return $data['inspectionResult']['indexStatusResult'] ?? [];
    }

    public function submit_sitemap(string $sitemap_url): void
    {
        $this->request('PUT', "https://www.googleapis.com/webmasters/v3/sites/{$this->site()}/sitemaps/" . rawurlencode($sitemap_url));
    }

    public function sitemaps(): array
    {
        return $this->request('GET', "https://www.googleapis.com/webmasters/v3/sites/{$this->site()}/sitemaps")['sitemap'] ?? [];
    }
}
