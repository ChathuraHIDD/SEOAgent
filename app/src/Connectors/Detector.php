<?php

namespace SEOAgentApp\Connectors;

use SEOAgentApp\Http;

/**
 * Works out what a domain runs on, so the user only has to type the domain.
 */
final class Detector
{
    /** @return array{ok:bool, base_url:string, platform:string, shop:?string, message:string} */
    public static function detect(string $input): array
    {
        $domain = strtolower(trim($input));
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = rtrim(explode('/', $domain)[0], '.');
        if ($domain === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(:\d+)?$|^localhost(:\d+)?$/', $domain)) {
            return ['ok' => false, 'base_url' => '', 'platform' => 'generic', 'shop' => null, 'message' => 'That does not look like a domain (example: mystore.com).'];
        }

        $r = Http::get('https://' . $domain . '/', ['timeout' => 25]);
        if ($r['status'] === 0) {
            $r = Http::get('http://' . $domain . '/', ['timeout' => 25]);
        }
        if ($r['status'] === 0) {
            return ['ok' => false, 'base_url' => '', 'platform' => 'generic', 'shop' => null, 'message' => "Could not reach $domain: " . $r['error']];
        }

        $final = $r['final_url'];
        $p = parse_url($final);
        $base = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? $domain) . (isset($p['port']) ? ':' . $p['port'] : '');
        $html = $r['body'];
        $h = $r['headers'];

        $isShopify = isset($h['x-shopid']) || isset($h['x-shopify-stage']) || str_contains($html, 'cdn.shopify.com') || str_contains($html, 'Shopify.theme');
        if ($isShopify) {
            $shop = preg_match('/Shopify\.shop\s*=\s*"([a-z0-9-]+\.myshopify\.com)"/i', $html, $m) ? strtolower($m[1]) : null;
            return ['ok' => true, 'base_url' => $base, 'platform' => 'shopify', 'shop' => $shop, 'message' => 'Shopify store detected.'];
        }

        $isWp = str_contains($html, '/wp-content/') || str_contains($html, '/wp-includes/')
            || str_contains($h['link'] ?? '', 'api.w.org');
        if (!$isWp) {
            $api = Http::get($base . '/wp-json/', ['timeout' => 15]);
            $isWp = $api['status'] === 200 && str_contains($api['body'], '"namespaces"');
        }
        if ($isWp) {
            $woo = str_contains($html, 'woocommerce');
            return ['ok' => true, 'base_url' => $base, 'platform' => 'wordpress', 'shop' => null,
                'message' => $woo ? 'WordPress + WooCommerce site detected.' : 'WordPress site detected.'];
        }

        return ['ok' => true, 'base_url' => $base, 'platform' => 'generic', 'shop' => null,
            'message' => 'Platform not recognised – the agent will audit, monitor and recommend fixes (read-only).'];
    }
}
