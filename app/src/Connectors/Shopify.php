<?php

namespace SEOAgentApp\Connectors;

use SEOAgentApp\Http;

/**
 * Shopify over the Admin GraphQL API with a custom-app access token.
 * Setup: Shopify Admin › Settings › Apps and sales channels › Develop apps › Create an app ›
 * Admin API scopes: read_products, write_products, read_content, write_content, read_files, write_files ›
 * Install › copy the Admin API access token (shpat_…).
 *
 * Editable: product and collection titles, descriptions, SEO titles and meta descriptions,
 * page titles/bodies/SEO, and image alt text. Nothing is installed in the theme.
 */
final class Shopify implements Connector
{
    public const API_VERSION = '2026-10';

    public function __construct(private string $baseUrl, private string $shop, private string $token)
    {
        $this->shop = strtolower(preg_replace('#^https?://#', '', rtrim($shop, '/')));
    }

    public function platform(): string
    {
        return 'shopify';
    }

    private function gql(string $query, array $variables = []): array
    {
        $r = Http::json('POST', "https://{$this->shop}/admin/api/" . self::API_VERSION . '/graphql.json',
            ['query' => $query, 'variables' => (object) $variables],
            ['X-Shopify-Access-Token' => $this->token], 60);
        if ($r['status'] !== 200) {
            return ['_error' => $r['status'] === 401 ? 'Access token rejected.' : 'Shopify HTTP ' . $r['status'] . ' ' . ($r['error'] ?? '')];
        }
        if (!empty($r['data']['errors'])) {
            return ['_error' => implode('; ', array_map(static fn ($e) => $e['message'] ?? 'error', $r['data']['errors']))];
        }
        return $r['data']['data'] ?? ['_error' => 'Empty response'];
    }

    private static function userErrors(array $payload): ?string
    {
        foreach ($payload as $v) {
            if (is_array($v) && !empty($v['userErrors'])) {
                return implode('; ', array_map(static fn ($e) => $e['message'], $v['userErrors']));
            }
        }
        return null;
    }

    public function test(): array
    {
        $d = $this->gql('{ shop { name myshopifyDomain primaryDomain { url } } }');
        if (isset($d['_error'])) {
            return ['ok' => false, 'message' => 'Could not connect to Shopify: ' . $d['_error'], 'capabilities' => []];
        }
        $probe = $this->gql('{ products(first: 1) { nodes { id } } collections(first: 1) { nodes { id } } }');
        if (isset($probe['_error'])) {
            return ['ok' => false, 'message' => 'Connected, but the token lacks product access (add read_products and write_products scopes).', 'capabilities' => []];
        }
        return ['ok' => true, 'message' => 'Connected to ' . $d['shop']['name'] . '.', 'capabilities' => [
            'products', 'collections', 'pages', 'SEO titles & meta descriptions', 'image alt text',
        ]];
    }

    public function canWrite(): bool
    {
        return true;
    }

    public function inventory(int $limit): array
    {
        $out = [];
        $sets = [
            ['products', 'product', 'status:active', '/products/'],
            ['collections', 'collection', null, '/collections/'],
            ['pages', 'page', null, '/pages/'],
        ];
        foreach ($sets as [$conn, $type, $filter, $path]) {
            $after = null;
            do {
                $args = 'first: 100' . ($after ? ', after: "' . $after . '"' : '') . ($filter ? ', query: "' . $filter . '"' : '');
                $d = $this->gql("{ $conn($args) { pageInfo { hasNextPage endCursor } nodes { id handle title } } }");
                if (isset($d['_error'])) {
                    break;
                }
                foreach ($d[$conn]['nodes'] as $n) {
                    $out[] = ['ref_type' => $type, 'ref_id' => $n['id'], 'url' => $this->baseUrl . $path . $n['handle'], 'title' => $n['title']];
                }
                $after = $d[$conn]['pageInfo']['hasNextPage'] ? $d[$conn]['pageInfo']['endCursor'] : null;
            } while ($after && count($out) < $limit);
        }
        return array_slice($out, 0, $limit);
    }

    public function fields(string $refType): array
    {
        return match ($refType) {
            'product', 'collection', 'page' => ['seo_title', 'meta_description', 'title', 'content'],
            default => [],
        };
    }

    public function writable(string $refType, string $field): bool
    {
        return $field === 'alt_text' || in_array($field, $this->fields($refType), true);
    }

    public function read(string $refType, string $refId): ?array
    {
        $vars = ['id' => $refId];
        switch ($refType) {
            case 'product':
                $d = $this->gql('query($id: ID!) { product(id: $id) {
                    title handle descriptionHtml productType vendor tags seo { title description }
                    priceRangeV2 { minVariantPrice { amount currencyCode } maxVariantPrice { amount } }
                    totalInventory options { name values }
                    collections(first: 5) { nodes { title } }
                    media(first: 15) { nodes { ... on MediaImage { id alt image { url } } } }
                } }', $vars);
                $p = $d['product'] ?? null;
                if (!$p) {
                    return null;
                }
                return [
                    'url' => $this->baseUrl . '/products/' . $p['handle'],
                    'title' => $p['title'],
                    'seo_title' => (string) ($p['seo']['title'] ?? ''),
                    'meta_description' => (string) ($p['seo']['description'] ?? ''),
                    'content' => (string) $p['descriptionHtml'],
                    'images' => array_values(array_map(static fn ($m) => ['id' => $m['id'], 'src' => $m['image']['url'] ?? '', 'alt' => (string) ($m['alt'] ?? '')],
                        array_filter($p['media']['nodes'], static fn ($m) => isset($m['id'])))),
                    'facts' => [
                        'vendor' => $p['vendor'], 'type' => $p['productType'], 'tags' => $p['tags'],
                        'price_from' => $p['priceRangeV2']['minVariantPrice']['amount'] ?? null,
                        'currency' => $p['priceRangeV2']['minVariantPrice']['currencyCode'] ?? null,
                        'in_stock' => ($p['totalInventory'] ?? 0) > 0, 'options' => $p['options'],
                        'collections' => array_column($p['collections']['nodes'], 'title'),
                    ],
                ];
            case 'collection':
                $d = $this->gql('query($id: ID!) { collection(id: $id) {
                    title handle descriptionHtml seo { title description } productsCount { count }
                    products(first: 12) { nodes { title } } image { altText url }
                } }', $vars);
                $c = $d['collection'] ?? null;
                if (!$c) {
                    return null;
                }
                return [
                    'url' => $this->baseUrl . '/collections/' . $c['handle'],
                    'title' => $c['title'],
                    'seo_title' => (string) ($c['seo']['title'] ?? ''),
                    'meta_description' => (string) ($c['seo']['description'] ?? ''),
                    'content' => (string) $c['descriptionHtml'],
                    'images' => [],
                    'facts' => ['item_count' => $c['productsCount']['count'] ?? null, 'sample_products' => array_column($c['products']['nodes'], 'title')],
                ];
            case 'page':
                $d = $this->gql('query($id: ID!) { page(id: $id) {
                    title handle body
                    titleTag: metafield(namespace: "global", key: "title_tag") { value }
                    descTag: metafield(namespace: "global", key: "description_tag") { value }
                } }', $vars);
                $p = $d['page'] ?? null;
                if (!$p) {
                    return null;
                }
                return [
                    'url' => $this->baseUrl . '/pages/' . $p['handle'],
                    'title' => $p['title'],
                    'seo_title' => (string) ($p['titleTag']['value'] ?? ''),
                    'meta_description' => (string) ($p['descTag']['value'] ?? ''),
                    'content' => (string) $p['body'],
                    'images' => [],
                    'facts' => [],
                ];
        }
        return null;
    }

    public function write(string $refType, string $refId, string $field, string $value): bool|string
    {
        if ($field === 'alt_text') {
            $d = $this->gql('mutation($files: [FileUpdateInput!]!) { fileUpdate(files: $files) { files { id } userErrors { field message } } }',
                ['files' => [['id' => $refId, 'alt' => $value]]]);
            return $d['_error'] ?? self::userErrors($d) ?? true;
        }

        if ($refType === 'page') {
            if ($field === 'seo_title' || $field === 'meta_description') {
                $d = $this->gql('mutation($m: [MetafieldsSetInput!]!) { metafieldsSet(metafields: $m) { metafields { id } userErrors { field message } } }',
                    ['m' => [['ownerId' => $refId, 'namespace' => 'global', 'key' => $field === 'seo_title' ? 'title_tag' : 'description_tag', 'type' => 'single_line_text_field', 'value' => $value]]]);
                return $d['_error'] ?? self::userErrors($d) ?? true;
            }
            $key = $field === 'title' ? 'title' : ($field === 'content' ? 'body' : null);
            if (!$key) {
                return "Field $field is not editable on pages.";
            }
            $d = $this->gql('mutation($id: ID!, $page: PageUpdateInput!) { pageUpdate(id: $id, page: $page) { page { id } userErrors { field message } } }',
                ['id' => $refId, 'page' => [$key => $value]]);
            return $d['_error'] ?? self::userErrors($d) ?? true;
        }

        $input = ['id' => $refId];
        switch ($field) {
            case 'title':
                $input['title'] = $value;
                break;
            case 'content':
                $input['descriptionHtml'] = $value;
                break;
            case 'seo_title':
                $input['seo'] = ['title' => $value];
                break;
            case 'meta_description':
                $input['seo'] = ['description' => $value];
                break;
            default:
                return "Field $field is not editable on $refType.";
        }
        if (isset($input['seo'])) {
            // Shopify replaces the whole SEO object, so keep the other half unchanged.
            $current = $this->read($refType, $refId);
            $input['seo'] += [
                'title' => $current['seo_title'] ?? '',
                'description' => $current['meta_description'] ?? '',
            ];
        }
        if ($refType === 'product') {
            $d = $this->gql('mutation($p: ProductUpdateInput!) { productUpdate(product: $p) { product { id } userErrors { field message } } }', ['p' => $input]);
        } elseif ($refType === 'collection') {
            $d = $this->gql('mutation($c: CollectionInput!) { collectionUpdate(input: $c) { collection { id } userErrors { field message } } }', ['c' => $input]);
        } else {
            return "Unsupported object type $refType.";
        }
        return $d['_error'] ?? self::userErrors($d) ?? true;
    }

    public function createDraft(string $title, string $html, string $seoTitle, string $metaDescription): ?string
    {
        $d = $this->gql('mutation($page: PageCreateInput!) { pageCreate(page: $page) { page { id } userErrors { field message } } }',
            ['page' => ['title' => $title, 'body' => $html, 'isPublished' => false]]);
        $id = $d['pageCreate']['page']['id'] ?? null;
        if (!$id) {
            return null;
        }
        $this->write('page', $id, 'seo_title', $seoTitle);
        $this->write('page', $id, 'meta_description', $metaDescription);
        $num = substr($id, strrpos($id, '/') + 1);
        return "https://{$this->shop}/admin/pages/$num";
    }
}
