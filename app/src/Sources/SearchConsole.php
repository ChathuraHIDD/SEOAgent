<?php

namespace SEOAgentApp\Sources;

use SEOAgentApp\App;
use SEOAgentApp\Http;

/**
 * Google Search Console via one service account for all sites.
 * Add the service account e-mail as a (Full) user to each property in Search Console.
 */
final class SearchConsole
{
    private static ?string $token = null;
    private static int $expires = 0;

    public function __construct(private string $property)
    {
    }

    public static function credentials(): ?array
    {
        $j = json_decode((string) App::setting('gsc_service_account'), true);
        return (is_array($j) && !empty($j['client_email']) && !empty($j['private_key'])) ? $j : null;
    }

    public function configured(): bool
    {
        return self::credentials() !== null && $this->property !== '';
    }

    private static function token(): string
    {
        if (self::$token && self::$expires > time() + 60) {
            return self::$token;
        }
        $c = self::credentials() ?? throw new \RuntimeException('No Google service account configured.');
        $b64 = static fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
            'iss' => $c['client_email'], 'scope' => 'https://www.googleapis.com/auth/webmasters',
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $sig, $c['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the Google token – check the service account private key.');
        }
        $r = Http::request('POST', 'https://oauth2.googleapis.com/token', ['form_params' => [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . $b64($sig),
        ]]);
        $d = json_decode($r['body'], true);
        if (empty($d['access_token'])) {
            throw new \RuntimeException('Google sign-in failed: ' . ($d['error_description'] ?? $r['body']));
        }
        self::$token = $d['access_token'];
        self::$expires = $now + (int) $d['expires_in'];
        return self::$token;
    }

    private function call(string $method, string $url, ?array $body = null): array
    {
        $r = Http::json($method, $url, $body, ['Authorization' => 'Bearer ' . self::token()]);
        if ($r['status'] >= 400 || $r['status'] === 0) {
            throw new \RuntimeException('Search Console: ' . ($r['data']['error']['message'] ?? $r['error'] ?? 'HTTP ' . $r['status']));
        }
        return $r['data'] ?? [];
    }

    private function site(): string
    {
        return rawurlencode($this->property);
    }

    /** List the properties the service account can see (used to verify setup). */
    public static function properties(): array
    {
        $r = Http::json('GET', 'https://www.googleapis.com/webmasters/v3/sites', null, ['Authorization' => 'Bearer ' . self::token()]);
        return array_column($r['data']['siteEntry'] ?? [], 'siteUrl');
    }

    public function searchAnalytics(string $start, string $end, array $dimensions, int $maxRows = 100000): array
    {
        $rows = [];
        $startRow = 0;
        do {
            $d = $this->call('POST', "https://www.googleapis.com/webmasters/v3/sites/{$this->site()}/searchAnalytics/query", [
                'startDate' => $start, 'endDate' => $end, 'dimensions' => $dimensions,
                'rowLimit' => 25000, 'startRow' => $startRow, 'type' => 'web',
            ]);
            $batch = $d['rows'] ?? [];
            array_push($rows, ...$batch);
            $startRow += 25000;
        } while (count($batch) === 25000 && count($rows) < $maxRows);
        return $rows;
    }

    public function inspect(string $url): array
    {
        $d = $this->call('POST', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
            'inspectionUrl' => $url, 'siteUrl' => $this->property,
        ]);
        return $d['inspectionResult']['indexStatusResult'] ?? [];
    }

    public function sitemaps(): array
    {
        return $this->call('GET', "https://www.googleapis.com/webmasters/v3/sites/{$this->site()}/sitemaps")['sitemap'] ?? [];
    }

    public function submitSitemap(string $url): void
    {
        $this->call('PUT', "https://www.googleapis.com/webmasters/v3/sites/{$this->site()}/sitemaps/" . rawurlencode($url));
    }
}
