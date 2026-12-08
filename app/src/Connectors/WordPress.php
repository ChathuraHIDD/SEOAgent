<?php

namespace SEOAgentApp\Connectors;

use SEOAgentApp\Crawler;
use SEOAgentApp\Http;

/**
 * WordPress / WooCommerce over the REST API with an Application Password
 * (WP Admin › Users › Profile › Application Passwords). Nothing is installed on the site.
 *
 * Editable: titles, page/post content, excerpts, WooCommerce product descriptions and short
 * descriptions, product-category and category descriptions, image alt text.
 * SEO title + meta description: written through Rank Math's REST endpoint when Rank Math is active;
 * otherwise they are produced as recommendations (Yoast/AIOSEO/SEOPress have no write API).
 */
final class WordPress implements Connector
{
    private ?array $namespaces = null;
    private ?string $apiRoot = null;

    public function __construct(private string $baseUrl, private string $username, private string $appPassword)
    {
    }

    public function platform(): string
    {
        return 'wordpress';
    }

    // ---- HTTP ----------------------------------------------------------------------

    private function root(): string
    {
        if ($this->apiRoot !== null) {
            return $this->apiRoot;
        }
        $r = Http::get($this->baseUrl . '/wp-json/', ['timeout' => 20]);
        $this->apiRoot = ($r['status'] === 200 && str_contains($r['body'], 'namespaces'))
            ? $this->baseUrl . '/wp-json/'
            : $this->baseUrl . '/?rest_route=/';
        $data = json_decode($r['status'] === 200 ? $r['body'] : (Http::get($this->apiRoot, ['timeout' => 20])['body']), true);
        $this->namespaces = $data['namespaces'] ?? [];
        return $this->apiRoot;
    }

    private function url(string $path, array $query = []): string
    {
        $root = $this->root();
        $path = ltrim($path, '/');
        $qs = $query ? http_build_query($query) : '';
        return str_contains($root, '?rest_route=')
            ? $root . $path . ($qs ? '&' . $qs : '')
            : $root . $path . ($qs ? '?' . $qs : '');
    }

    private function call(string $method, string $path, ?array $body = null, array $query = []): array
    {
        return Http::json($method, $this->url($path, $query), $body, [
            'Authorization' => 'Basic ' . base64_encode($this->username . ':' . str_replace(' ', '', $this->appPassword)),
        ]);
    }

    private function has(string $ns): bool
    {
        $this->root();
        return in_array($ns, $this->namespaces ?? [], true);
    }

    private function error(array $r): string
    {
        return ($r['data']['message'] ?? null) ?: ($r['error'] ?: 'HTTP ' . $r['status']);
    }

    // ---- connection ---------------------------------------------------------------------

    public function test(): array
    {
        $me = $this->call('GET', 'wp/v2/users/me', null, ['context' => 'edit']);
        if ($me['status'] !== 200) {
            $hint = $me['status'] === 401
                ? 'Login rejected. Use your WordPress username and an Application Password (WP Admin › Users › Profile › Application Passwords), not your normal password.'
                : 'Could not reach the WordPress REST API: ' . $this->error($me);
            return ['ok' => false, 'message' => $hint, 'capabilities' => []];
        }
        $caps = $me['data']['capabilities'] ?? [];
        if (empty($caps['edit_pages']) && empty($caps['edit_posts'])) {
            return ['ok' => false, 'message' => 'This user cannot edit content. Use an Administrator or Editor account.', 'capabilities' => []];
        }
        $features = ['pages', 'posts', 'image alt text'];
        if ($this->has('wc/v3')) {
            $features[] = 'WooCommerce products & categories';
        }
        $features[] = $this->has('rankmath/v1') ? 'SEO titles & meta (Rank Math)' : 'SEO titles & meta as recommendations (no Rank Math)';
        return ['ok' => true, 'message' => 'Connected as ' . ($me['data']['name'] ?? $this->username) . '.', 'capabilities' => $features];
    }

    public function canWrite(): bool
    {
        return true;
    }

    // ---- inventory -----------------------------------------------------------------------

    public function inventory(int $limit): array
    {
        $out = [];
        $collect = function (string $path, string $type, callable $map) use (&$out, $limit) {
            for ($page = 1; $page <= 50 && count($out) < $limit; $page++) {
                $r = $this->call('GET', $path, null, ['per_page' => 100, 'page' => $page] + ($type === 'product' ? ['status' => 'publish'] : []) + (in_array($type, ['post', 'page'], true) ? ['status' => 'publish', '_fields' => 'id,link,title'] : []));
                if ($r['status'] !== 200 || !is_array($r['data']) || !$r['data']) {
                    break;
                }
                foreach ($r['data'] as $item) {
                    $out[] = $map($item);
                }
                if (count($r['data']) < 100) {
                    break;
                }
            }
        };
        $collect('wp/v2/pages', 'page', static fn ($p) => ['ref_type' => 'page', 'ref_id' => (string) $p['id'], 'url' => $p['link'], 'title' => html_entity_decode($p['title']['rendered'] ?? '')]);
        if ($this->has('wc/v3')) {
            $collect('wc/v3/products', 'product', static fn ($p) => ['ref_type' => 'product', 'ref_id' => (string) $p['id'], 'url' => $p['permalink'], 'title' => $p['name']]);
            $collect('wc/v3/products/categories', 'product_cat', fn ($c) => ['ref_type' => 'product_cat', 'ref_id' => (string) $c['id'], 'url' => $this->termLink('product_cat', $c), 'title' => $c['name']]);
        }
        $collect('wp/v2/posts', 'post', static fn ($p) => ['ref_type' => 'post', 'ref_id' => (string) $p['id'], 'url' => $p['link'], 'title' => html_entity_decode($p['title']['rendered'] ?? '')]);
        $collect('wp/v2/categories', 'category', static fn ($c) => ['ref_type' => 'category', 'ref_id' => (string) $c['id'], 'url' => $c['link'], 'title' => $c['name']]);
        return array_values(array_filter(array_slice($out, 0, $limit), static fn ($i) => $i['url'] !== ''));
    }

    private function termLink(string $tax, array $c): string
    {
        if (!empty($c['link'])) {
            return $c['link'];
        }
        $r = $this->call('GET', 'wp/v2/product_cat/' . $c['id'], null, ['_fields' => 'link']);
        return $r['data']['link'] ?? $this->baseUrl . '/product-category/' . $c['slug'] . '/';
    }

    // ---- read / write ----------------------------------------------------------------------

    public function fields(string $refType): array
    {
        // SEO fields are always proposed; writable() decides whether they are applied or recommended.
        $seo = ['seo_title', 'meta_description'];
        return match ($refType) {
            'page', 'post'  => array_merge($seo, ['title', 'content']),
            'product'       => array_merge($seo, ['title', 'content', 'excerpt']),
            'product_cat', 'category' => array_merge($seo, ['content']),
            default         => [],
        };
    }

    /** Fields that can be written directly (others become recommendations). */
    public function writable(string $refType, string $field): bool
    {
        if (in_array($field, ['seo_title', 'meta_description'], true)) {
            return $this->has('rankmath/v1');
        }
        return in_array($field, $this->fields($refType), true) || $field === 'alt_text';
    }

    private function endpoint(string $refType, string $refId): ?string
    {
        return match ($refType) {
            'page'        => "wp/v2/pages/$refId",
            'post'        => "wp/v2/posts/$refId",
            'product'     => "wc/v3/products/$refId",
            'product_cat' => "wc/v3/products/categories/$refId",
            'category'    => "wp/v2/categories/$refId",
            'image'       => "wp/v2/media/$refId",
            default       => null,
        };
    }

    public function read(string $refType, string $refId): ?array
    {
        $ep = $this->endpoint($refType, $refId);
        if (!$ep) {
            return null;
        }
        $r = $this->call('GET', $ep, null, in_array($refType, ['page', 'post', 'category', 'image'], true) ? ['context' => 'edit'] : []);
        if ($r['status'] !== 200 || !is_array($r['data'])) {
            return null;
        }
        $d = $r['data'];
        $out = ['images' => [], 'facts' => []];

        switch ($refType) {
            case 'page':
            case 'post':
                $out['url'] = $d['link'];
                $out['title'] = $d['title']['raw'] ?? '';
                $out['content'] = $d['content']['raw'] ?? '';
                $out['excerpt'] = $d['excerpt']['raw'] ?? '';
                $out['images'] = $this->attachedImages((int) $refId, (int) ($d['featured_media'] ?? 0), $out['content']);
                $out['language'] = $d['lang'] ?? null; // Polylang adds "lang"
                break;
            case 'product':
                $out['url'] = $d['permalink'];
                $out['title'] = $d['name'];
                $out['content'] = $d['description'];
                $out['excerpt'] = $d['short_description'];
                foreach ($d['images'] ?? [] as $img) {
                    $out['images'][] = ['id' => (string) $img['id'], 'src' => $img['src'], 'alt' => (string) ($img['alt'] ?? '')];
                }
                $out['facts'] = [
                    'sku' => $d['sku'] ?? '', 'price' => $d['price'] ?? '', 'regular_price' => $d['regular_price'] ?? '',
                    'stock_status' => $d['stock_status'] ?? '', 'categories' => array_column($d['categories'] ?? [], 'name'),
                    'tags' => array_column($d['tags'] ?? [], 'name'),
                    'attributes' => array_map(static fn ($a) => ['name' => $a['name'], 'options' => $a['options']], $d['attributes'] ?? []),
                    'average_rating' => $d['average_rating'] ?? '', 'rating_count' => $d['rating_count'] ?? 0,
                ];
                $out['language'] = $d['lang'] ?? null;
                break;
            case 'product_cat':
            case 'category':
                $out['url'] = $d['link'] ?? $this->termLink($refType, $d);
                $out['title'] = $d['name'];
                $out['content'] = $d['description'] ?? '';
                $out['facts'] = ['item_count' => $d['count'] ?? 0];
                break;
            case 'image':
                $out['url'] = $d['source_url'];
                $out['alt_text'] = $d['alt_text'] ?? '';
                return $out;
        }

        // Current SEO title / meta as search engines see them (works with every SEO plugin).
        $rendered = (new Crawler())->fetch($out['url'], false);
        $out['seo_title'] = $rendered['title'] ?? '';
        $out['meta_description'] = $rendered['meta_description'] ?? '';
        $out['language'] = $out['language'] ?: ($rendered['lang'] ?? '');
        if ($this->has('rankmath/v1')) {
            // Store the raw Rank Math values so undo restores exactly what was there.
            $out['seo_title_raw'] = $this->rankMathMeta($refType, (int) $refId, 'rank_math_title', $d);
            $out['meta_description_raw'] = $this->rankMathMeta($refType, (int) $refId, 'rank_math_description', $d);
        }
        return $out;
    }

    private function rankMathMeta(string $refType, int $id, string $key, array $d): string
    {
        // Rank Math exposes its meta in the REST response when "Headless CMS support" is on; otherwise unknown.
        return (string) ($d['meta'][$key] ?? $d[$key] ?? '');
    }

    private function attachedImages(int $postId, int $featured, string $content): array
    {
        $ids = $featured ? [$featured] : [];
        if (preg_match_all('/wp-image-(\d+)/', $content, $m)) {
            $ids = array_merge($ids, array_map('intval', $m[1]));
        }
        $ids = array_slice(array_unique($ids), 0, 20);
        if (!$ids) {
            return [];
        }
        $r = $this->call('GET', 'wp/v2/media', null, ['include' => implode(',', $ids), 'per_page' => 20, 'context' => 'edit', '_fields' => 'id,source_url,alt_text']);
        $out = [];
        foreach (is_array($r['data']) ? $r['data'] : [] as $m) {
            $out[] = ['id' => (string) $m['id'], 'src' => $m['source_url'], 'alt' => (string) ($m['alt_text'] ?? '')];
        }
        return $out;
    }

    public function write(string $refType, string $refId, string $field, string $value): bool|string
    {
        if ($field === 'alt_text') {
            $r = $this->call('POST', "wp/v2/media/$refId", ['alt_text' => $value]);
            return $r['status'] === 200 ? true : $this->error($r);
        }
        if ($field === 'seo_title' || $field === 'meta_description') {
            if (!$this->has('rankmath/v1')) {
                return 'No SEO plugin write access (install Rank Math to let the agent edit SEO titles and meta descriptions).';
            }
            $key = $field === 'seo_title' ? 'rank_math_title' : 'rank_math_description';
            $r = $this->call('POST', 'rankmath/v1/updateMeta', [
                'objectType' => in_array($refType, ['product_cat', 'category'], true) ? 'term' : 'post',
                'objectID'   => (int) $refId,
                'meta'       => [$key => $value],
            ]);
            return $r['status'] === 200 ? true : 'Rank Math: ' . $this->error($r);
        }

        $ep = $this->endpoint($refType, $refId);
        $isWoo = in_array($refType, ['product', 'product_cat'], true);
        $map = match (true) {
            $refType === 'product' => ['title' => 'name', 'content' => 'description', 'excerpt' => 'short_description'],
            in_array($refType, ['product_cat', 'category'], true) => ['content' => 'description'],
            default => ['title' => 'title', 'content' => 'content', 'excerpt' => 'excerpt'],
        };
        if (!$ep || !isset($map[$field])) {
            return "Field $field is not editable on $refType.";
        }
        $r = $this->call($isWoo ? 'PUT' : 'POST', $ep, [$map[$field] => $value]);
        return in_array($r['status'], [200, 201], true) ? true : $this->error($r);
    }

    public function createDraft(string $title, string $html, string $seoTitle, string $metaDescription): ?string
    {
        $r = $this->call('POST', 'wp/v2/posts', ['title' => $title, 'content' => $html, 'status' => 'draft']);
        if ($r['status'] !== 201) {
            return null;
        }
        $id = (int) $r['data']['id'];
        if ($this->has('rankmath/v1')) {
            $this->call('POST', 'rankmath/v1/updateMeta', ['objectType' => 'post', 'objectID' => $id, 'meta' => ['rank_math_title' => $seoTitle, 'rank_math_description' => $metaDescription]]);
        }
        return $this->baseUrl . '/wp-admin/post.php?post=' . $id . '&action=edit';
    }
}
