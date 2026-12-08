<?php

namespace SEOAgentApp;

use SEOAgentApp\Connectors\Connector;

/**
 * A connected website with its credentials (decrypted on demand) and per-site settings.
 */
final class Site
{
    public function __construct(public array $row)
    {
    }

    public static function find(int $id): ?Site
    {
        $row = Db::one('SELECT * FROM sites WHERE id=?', [$id]);
        return $row ? new Site($row) : null;
    }

    /** @return Site[] */
    public static function all(): array
    {
        return array_map(static fn ($r) => new Site($r), Db::all('SELECT * FROM sites ORDER BY domain'));
    }

    public static function configDefaults(): array
    {
        return [
            'auto_apply_tier'      => 'low',     // none | low | medium | high
            'dry_run'              => true,
            'max_auto_changes_day' => 40,
            'page_cooldown_days'   => 21,
            'auto_revert'          => true,
            'revert_threshold_pct' => 20,
            'protected_urls'       => '',        // one URL (or URL prefix) per line
            'brand_name'           => '',
            'business_summary'     => '',
            'target_market'        => '',
            'brand_voice'          => 'Premium, confident and precise. Never hype, never clickbait. Short, elegant sentences.',
            'banned_phrases'       => 'cheap, best ever, #1, guaranteed',
            'gsc_property'         => '',        // e.g. sc-domain:example.com
            'competitors'          => '',
            'seed_keywords'        => '',
            'dataforseo_location'  => 2840,
            'dataforseo_language'  => 'en',
            'max_pages'            => 2000,
        ];
    }

    public function id(): int
    {
        return (int) $this->row['id'];
    }

    public function domain(): string
    {
        return $this->row['domain'];
    }

    public function baseUrl(): string
    {
        return rtrim($this->row['base_url'], '/');
    }

    public function platform(): string
    {
        return $this->row['platform'];
    }

    public function running(): bool
    {
        return $this->row['status'] === 'running';
    }

    public function config(?string $key = null): mixed
    {
        $cfg = array_merge(self::configDefaults(), json_decode($this->row['config'] ?: '{}', true) ?: []);
        return $key === null ? $cfg : ($cfg[$key] ?? null);
    }

    public function setConfig(array $values): void
    {
        $cfg = array_merge($this->config(), $values);
        Db::update('sites', ['config' => json_encode($cfg)], ['id' => $this->id()]);
        $this->row['config'] = json_encode($cfg);
    }

    public function credentials(): array
    {
        return json_decode(Crypto::decrypt((string) $this->row['credentials']), true) ?: [];
    }

    public function setCredentials(array $creds): void
    {
        $enc = Crypto::encrypt(json_encode($creds));
        Db::update('sites', ['credentials' => $enc], ['id' => $this->id()]);
        $this->row['credentials'] = $enc;
    }

    public function connector(): Connector
    {
        return Connectors\Factory::for($this);
    }

    public function lines(string $key): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $this->config($key)))));
    }

    public function competitorDomains(): array
    {
        return array_values(array_unique(array_filter(array_map(static function ($d) {
            $d = strtolower(trim($d));
            $d = preg_replace('#^https?://#', '', $d);
            $d = preg_replace('#^www\.#', '', $d);
            return rtrim(explode('/', $d)[0], '.');
        }, $this->lines('competitors')))));
    }

    public function isProtected(string $url): bool
    {
        foreach ($this->lines('protected_urls') as $p) {
            if ($p !== '' && str_starts_with(Text::normalizeUrl($url), Text::normalizeUrl($p))) {
                return true;
            }
        }
        return false;
    }

    public function lastRuns(): array
    {
        return json_decode($this->row['last_runs'] ?: '{}', true) ?: [];
    }

    public function markRun(string $task): void
    {
        $runs = json_decode((string) Db::value('SELECT last_runs FROM sites WHERE id=?', [$this->id()]) ?: '{}', true) ?: [];
        $runs[$task] = time();
        Db::update('sites', ['last_runs' => json_encode($runs)], ['id' => $this->id()]);
        $this->row['last_runs'] = json_encode($runs);
    }

    public function brandName(): string
    {
        return (string) ($this->config('brand_name') ?: $this->domain());
    }
}
