<?php

namespace SEOAgentApp;

/**
 * Platform-independent crawler: discovers URLs from sitemaps and reads pages the way a
 * search engine sees them. Polite: honours robots.txt for other people's sites, rate-limits.
 */
final class Crawler
{
    private array $robots = [];

    /** @return array<string,string> url => lastmod, newest first */
    public function sitemapUrls(string $baseUrl, int $limit = 2000): array
    {
        $base = rtrim($baseUrl, '/');
        $robots = $this->robots($base);
        $maps = $robots['sitemaps'] ?: [
            $base . '/sitemap.xml', $base . '/sitemap_index.xml', $base . '/wp-sitemap.xml', $base . '/sitemaps.xml',
        ];
        $out = [];
        $visited = [];
        while ($maps && count($visited) < 25 && count($out) < $limit) {
            $map = array_shift($maps);
            if (isset($visited[$map])) {
                continue;
            }
            $visited[$map] = true;
            $r = Http::get($map, ['timeout' => 30]);
            if ($r['status'] !== 200 || !str_contains($r['body'], '<')) {
                continue;
            }
            $xml = $r['body'];
            if (str_starts_with($xml, "\x1f\x8b")) {
                $xml = (string) @gzdecode($xml);
            }
            if (stripos($xml, '<sitemapindex') !== false) {
                preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\s\]]+)#i', $xml, $m);
                // Prefer product / collection / page sitemaps over tags, authors and images.
                $maps = array_merge($maps, array_map('html_entity_decode', $m[1]));
                $maps = array_values(array_filter(array_unique($maps), static fn ($u) => !isset($visited[$u])));
                usort($maps, static fn ($a, $b) => self::sitemapRank($a) <=> self::sitemapRank($b));
                $maps = array_slice($maps, 0, 25);
                continue;
            }
            preg_match_all('#<url>(.*?)</url>#is', $xml, $entries);
            foreach ($entries[1] as $e) {
                if (preg_match('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\s\]]+)#i', $e, $loc)) {
                    $lm = preg_match('#<lastmod>\s*([^<\s]+)#i', $e, $l) ? $l[1] : '';
                    $out[html_entity_decode($loc[1])] = $lm;
                }
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        // Fall back to the home page's links if there is no sitemap.
        if (!$out) {
            $home = $this->fetch($base . '/', false);
            foreach ($home['internal_links'] ?? [] as $u) {
                $out[$u] = '';
            }
            $out = [$base . '/' => ''] + $out;
        }
        arsort($out);
        return $out;
    }

    private static function sitemapRank(string $u): int
    {
        if (preg_match('/product|collection|categor|page|post/i', $u)) {
            return 0;
        }
        if (preg_match('/tag|author|image|video|attachment|format/i', $u)) {
            return 2;
        }
        return 1;
    }

    public function robots(string $baseUrl): array
    {
        $host = Text::host($baseUrl);
        if (isset($this->robots[$host])) {
            return $this->robots[$host];
        }
        $r = Http::get(rtrim($baseUrl, '/') . '/robots.txt', ['timeout' => 15]);
        $raw = $r['status'] === 200 ? $r['body'] : '';
        $disallow = [];
        $inStar = false;
        $sitemaps = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $m)) {
                $inStar = trim($m[1]) === '*';
            } elseif ($inStar && preg_match('/^Disallow:\s*(\S*)/i', $line, $m) && $m[1] !== '') {
                $disallow[] = $m[1];
            } elseif (preg_match('/^Sitemap:\s*(\S+)/i', $line, $m)) {
                $sitemaps[] = $m[1];
            }
        }
        return $this->robots[$host] = ['raw' => $raw, 'status' => $r['status'], 'disallow' => $disallow, 'sitemaps' => $sitemaps];
    }

    public function allowed(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $scheme = parse_url($url, PHP_URL_SCHEME) ?: 'https';
        foreach ($this->robots($scheme . '://' . parse_url($url, PHP_URL_HOST))['disallow'] as $rule) {
            $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')) . '#';
            if (preg_match($re, $path)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Fetch and parse one page.
     * @param bool $respectRobots true for third-party (competitor) sites.
     */
    public function fetch(string $url, bool $respectRobots = true): ?array
    {
        if ($respectRobots && !$this->allowed($url)) {
            return null;
        }
        $r = Http::get($url, ['timeout' => 30, 'max_bytes' => 4_000_000]);
        $page = ['url' => $url, 'status' => $r['status'], 'final_url' => $r['final_url'], 'error' => $r['error']];
        if ($r['status'] !== 200 || stripos($r['headers']['content-type'] ?? 'text/html', 'html') === false) {
            return $page;
        }
        return $page + self::parse($r['body'], $url, $r['headers']);
    }

    public static function parse(string $html, string $url, array $headers = []): array
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        $xp = new \DOMXPath($doc);

        $text = static fn (?\DOMNode $n) => $n ? Text::clean($n->textContent) : '';
        $attr = static fn (string $q, string $a) => ($n = $xp->query($q)->item(0)) instanceof \DOMElement ? trim($n->getAttribute($a)) : '';

        $h1s = [];
        foreach ($xp->query('//h1') as $h) {
            $h1s[] = $text($h);
        }
        $headings = [];
        foreach ($xp->query('//h2|//h3') as $h) {
            $t = $text($h);
            if ($t !== '') {
                $headings[] = strtoupper($h->nodeName) . ': ' . $t;
            }
        }

        $images = [];
        foreach ($xp->query('//img') as $img) {
            /** @var \DOMElement $img */
            $src = $img->getAttribute('src') ?: $img->getAttribute('data-src');
            if ($src === '' || str_starts_with($src, 'data:')) {
                continue;
            }
            $images[] = ['src' => self::absolute($src, $url), 'alt' => $img->hasAttribute('alt') ? trim($img->getAttribute('alt')) : null];
        }

        $host = Text::host($url);
        $internal = [];
        $external = [];
        foreach ($xp->query('//a[@href]') as $a) {
            /** @var \DOMElement $a */
            $href = trim($a->getAttribute('href'));
            if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|\#)#i', $href)) {
                continue;
            }
            $abs = (string) strtok(self::absolute($href, $url), '#');
            if (Text::host($abs) === $host) {
                $internal[$abs] = true;
            } elseif (str_starts_with($abs, 'http')) {
                $external[$abs] = true;
            }
        }

        $schema = [];
        foreach ($xp->query('//script[@type="application/ld+json"]') as $s) {
            if (preg_match_all('/"@type"\s*:\s*"([^"]+)"/', $s->textContent, $m)) {
                $schema = array_merge($schema, $m[1]);
            }
        }

        $robotsMeta = strtolower($attr('//meta[translate(@name,"ROBOTS","robots")="robots"]', 'content') . ' ' . ($headers['x-robots-tag'] ?? ''));
        $main = $xp->query('//main')->item(0) ?? $xp->query('//body')->item(0);
        $bodyHtml = $main ? $doc->saveHTML($main) : $html;

        return [
            'title'            => $text($xp->query('//title')->item(0)),
            'meta_description' => $attr('//meta[translate(@name,"DESCRIPTION","description")="description"]', 'content'),
            'canonical'        => ($c = trim($attr('//link[@rel="canonical"]', 'href'))) === '' ? '' : self::absolute($c, $url),
            'lang'             => $attr('//html', 'lang'),
            'viewport'         => $attr('//meta[@name="viewport"]', 'content') !== '',
            'noindex'          => str_contains($robotsMeta, 'noindex'),
            'h1s'              => $h1s,
            'headings'         => array_slice($headings, 0, 60),
            'images'           => $images,
            'internal_links'   => array_keys($internal),
            'external_links'   => array_keys($external),
            'schema_types'     => array_values(array_unique($schema)),
            'word_count'       => Text::words($bodyHtml),
            'simhash'          => Text::simhash($bodyHtml),
            'text_excerpt'     => Text::truncate(Text::plain($bodyHtml), 6000),
            'og_title'         => $attr('//meta[@property="og:title"]', 'content'),
        ];
    }

    public static function absolute(string $href, string $base): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($href, '//')) {
            return ($p['scheme'] ?? 'https') . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
        return $origin . $dir . $href;
    }
}
