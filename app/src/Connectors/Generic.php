<?php

namespace SEOAgentApp\Connectors;

use SEOAgentApp\Crawler;

/**
 * Any website, no credentials: read-only. The agent audits, monitors and writes
 * ready-to-paste recommendations instead of editing the site.
 */
final class Generic implements Connector
{
    public function __construct(private string $baseUrl)
    {
    }

    public function platform(): string
    {
        return 'generic';
    }

    public function test(): array
    {
        return ['ok' => true, 'message' => 'Read-only access: audit, monitoring and recommendations.', 'capabilities' => ['read']];
    }

    public function canWrite(): bool
    {
        return false;
    }

    public function inventory(int $limit): array
    {
        $out = [];
        foreach ((new Crawler())->sitemapUrls($this->baseUrl, $limit) as $url => $lm) {
            $out[] = ['ref_type' => 'page', 'ref_id' => $url, 'url' => $url, 'title' => ''];
        }
        return $out;
    }

    public function fields(string $refType): array
    {
        // Proposals are still generated for these, as recommendations.
        return ['seo_title', 'meta_description', 'title'];
    }

    public function writable(string $refType, string $field): bool
    {
        return false;
    }

    public function read(string $refType, string $refId): ?array
    {
        $p = (new Crawler())->fetch($refId, false);
        if (!$p || ($p['status'] ?? 0) !== 200) {
            return null;
        }
        return [
            'url'              => $refId,
            'title'            => $p['h1s'][0] ?? '',
            'seo_title'        => $p['title'],
            'meta_description' => $p['meta_description'],
            'content'          => $p['text_excerpt'],
            'language'         => $p['lang'],
            'images'           => array_map(static fn ($i) => ['id' => $i['src'], 'src' => $i['src'], 'alt' => (string) $i['alt']], array_slice($p['images'], 0, 12)),
            'facts'            => ['headings' => $p['headings']],
            'content_is_text'  => true,
        ];
    }

    public function write(string $refType, string $refId, string $field, string $value): bool|string
    {
        return 'This site is connected read-only. Apply the recommendation manually, or add access.';
    }

    public function createDraft(string $title, string $html, string $seoTitle, string $metaDescription): ?string
    {
        return null;
    }
}
