<?php

namespace SEOAgent\Sources;

use SEOAgent\Settings;

/**
 * IndexNow: tells Bing, Yandex, Seznam, Naver (and through Bing, ChatGPT Search / Copilot)
 * about changed URLs within minutes instead of waiting for a recrawl.
 */
final class IndexNow
{
    public static function register(): void
    {
        add_action('init', [self::class, 'serve_key'], 1);
        add_action('seo_agent_change_applied', [self::class, 'on_change']);
        add_action('shutdown', [self::class, 'flush']);
    }

    private static array $queue = [];

    public static function serve_key(): void
    {
        $key = (string) Settings::get('indexnow_key');
        if ($key === '') {
            return;
        }
        $path = (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === '/' . $key . '.txt') {
            header('Content-Type: text/plain; charset=utf-8');
            echo esc_html($key);
            exit;
        }
    }

    public static function on_change(array $change): void
    {
        if (!empty($change['url'])) {
            self::$queue[] = $change['url'];
        }
    }

    public static function flush(): void
    {
        if (!self::$queue) {
            return;
        }
        self::submit(array_values(array_unique(self::$queue)));
        self::$queue = [];
    }

    public static function submit(array $urls): void
    {
        $key = (string) Settings::get('indexnow_key');
        if ($key === '' || !$urls) {
            return;
        }
        wp_remote_post('https://api.indexnow.org/indexnow', [
            'timeout'  => 15,
            'blocking' => false,
            'headers'  => ['Content-Type' => 'application/json; charset=utf-8'],
            'body'     => wp_json_encode([
                'host'        => wp_parse_url(home_url(), PHP_URL_HOST),
                'key'         => $key,
                'keyLocation' => home_url('/' . $key . '.txt'),
                'urlList'     => array_slice($urls, 0, 10000),
            ]),
        ]);
    }
}
