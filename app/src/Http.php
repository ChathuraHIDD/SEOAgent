<?php

namespace SEOAgentApp;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Small HTTP helper. Never throws for HTTP status codes: callers inspect ['status'].
 */
final class Http
{
    public const UA = 'Mozilla/5.0 (compatible; SEO-Agent/2.0; +https://github.com/ChathuraHIDD/SEOAgent)';

    private static ?Client $client = null;

    private static function client(): Client
    {
        return self::$client ??= new Client([
            'http_errors'     => false,
            'timeout'         => 30,
            'connect_timeout' => 10,
            'headers'         => ['User-Agent' => self::UA],
            'allow_redirects' => ['max' => 5, 'track_redirects' => true],
        ]);
    }

    /**
     * @return array{status:int, body:string, headers:array, error:?string, final_url:string}
     */
    public static function request(string $method, string $url, array $options = []): array
    {
        $max = $options['max_bytes'] ?? null;
        unset($options['max_bytes']);
        try {
            $res = self::client()->request($method, $url, $options);
            $redirects = $res->getHeader('X-Guzzle-Redirect-History');
            $body = (string) $res->getBody();
            if ($max !== null) {
                $body = substr($body, 0, (int) $max);
            }
            return [
                'status'    => $res->getStatusCode(),
                'body'      => $body,
                'headers'   => array_change_key_case(array_map(static fn ($v) => implode(', ', $v), $res->getHeaders())),
                'error'     => null,
                'final_url' => $redirects ? end($redirects) : $url,
            ];
        } catch (GuzzleException $e) {
            return ['status' => 0, 'body' => '', 'headers' => [], 'error' => $e->getMessage(), 'final_url' => $url];
        }
    }

    public static function get(string $url, array $options = []): array
    {
        return self::request('GET', $url, $options);
    }

    public static function json(string $method, string $url, ?array $payload = null, array $headers = [], int $timeout = 60): array
    {
        $opts = ['headers' => $headers + ['Accept' => 'application/json'], 'timeout' => $timeout];
        if ($payload !== null) {
            $opts['json'] = $payload;
        }
        $r = self::request($method, $url, $opts);
        $r['data'] = json_decode($r['body'], true);
        return $r;
    }
}
