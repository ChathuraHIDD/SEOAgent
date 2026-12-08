<?php

namespace SEOAgentApp;

/**
 * App-wide settings (key/value in SQLite), secrets encryption and paths.
 */
final class App
{
    public const VERSION = '2.0.0';

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    public static function dataDir(): string
    {
        $dir = getenv('SEO_AGENT_DATA') ?: self::root() . '/data';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /** Global settings with defaults. */
    public static function defaults(): array
    {
        return [
            'anthropic_api_key'   => '',
            'model'               => 'claude-opus-5-5',
            'max_llm_calls_day'   => 300,
            'monthly_budget_usd'  => 150,
            'gsc_service_account' => '',   // one Google service account can be added to every Search Console property
            'bing_api_key'        => '',   // one Bing key covers all sites in the Bing account
            'pagespeed_api_key'   => '',
            'dataforseo_login'    => '',
            'dataforseo_password' => '',
        ];
    }

    public static function setting(string $key): mixed
    {
        $v = Db::value('SELECT value FROM settings WHERE key=?', [$key]);
        if ($v === null) {
            return self::defaults()[$key] ?? null;
        }
        $decoded = json_decode($v, true);
        return in_array($key, self::secretKeys(), true) ? Crypto::decrypt((string) $decoded) : $decoded;
    }

    public static function setSetting(string $key, mixed $value): void
    {
        if (in_array($key, self::secretKeys(), true)) {
            $value = $value === '' ? '' : Crypto::encrypt((string) $value);
        }
        Db::exec('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$key, json_encode($value)]);
    }

    private static function secretKeys(): array
    {
        return ['anthropic_api_key', 'gsc_service_account', 'bing_api_key', 'pagespeed_api_key', 'dataforseo_password'];
    }
}
