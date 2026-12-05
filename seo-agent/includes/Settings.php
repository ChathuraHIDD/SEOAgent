<?php

namespace SEOAgent;

/**
 * Typed access to the plugin's settings (one serialised option).
 */
final class Settings
{
    public const OPTION = 'seo_agent_settings';

    public static function defaults(): array
    {
        return [
            // Master switches
            'enabled'               => false,       // agent does nothing until the owner switches it on
            'dry_run'               => true,        // propose only, never write – start safe

            // Autonomy: changes at or below this tier are applied without approval.
            // none | low | medium | high
            'auto_apply_tier'       => 'low',
            'max_auto_changes_day'  => 40,
            'page_cooldown_days'    => 21,          // don't touch the same field of a page again within N days
            'protected_ids'         => '',          // comma separated post IDs never touched
            'auto_revert'           => true,        // roll back changes that measurably hurt performance
            'revert_threshold_pct'  => 20,          // relative click drop (vs site trend) that triggers rollback

            // Claude
            'anthropic_api_key'     => '',
            'model'                 => 'claude-opus-5-5',
            'max_llm_calls_day'     => 150,
            'monthly_budget_usd'    => 100,

            // Brand
            'brand_name'            => get_bloginfo('name'),
            'brand_voice'           => "Premium, confident and precise. Never hype, never clickbait. Short, elegant sentences.",
            'banned_phrases'        => "cheap, best ever, #1, guaranteed",
            'target_market'         => '',
            'business_summary'      => '',

            // Data sources
            'gsc_site_url'          => '',          // e.g. sc-domain:example.com or https://example.com/
            'gsc_service_account'   => '',          // JSON key of a Google service account added as a user in GSC
            'bing_api_key'          => '',
            'pagespeed_api_key'     => '',
            'indexnow_key'          => '',
            'dataforseo_login'      => '',
            'dataforseo_password'   => '',
            'dataforseo_location'   => 2840,        // 2840 = United States
            'dataforseo_language'   => 'en',

            // Competitors & keywords
            'competitors'           => '',          // one domain per line
            'seed_keywords'         => '',          // one per line
            'max_competitor_pages'  => 60,

            // AI search visibility
            'allow_ai_search_bots'  => true,        // OAI-SearchBot, PerplexityBot, Claude-SearchBot …
            'allow_ai_training_bots'=> false,       // GPTBot, Google-Extended, ClaudeBot, CCBot …
            'llms_txt'              => true,

            // Post types the agent works on
            'post_types'            => ['post', 'page', 'product'],
            'taxonomies'            => ['product_cat', 'category'],
        ];
    }

    public static function install_defaults(): void
    {
        $existing = get_option(self::OPTION);
        if (!is_array($existing)) {
            $defaults = self::defaults();
            $defaults['indexnow_key'] = wp_generate_password(32, false, false);
            add_option(self::OPTION, $defaults, '', false);
        }
    }

    public static function all(): array
    {
        $saved = get_option(self::OPTION, []);
        return array_merge(self::defaults(), is_array($saved) ? $saved : []);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        return $all[$key] ?? $default;
    }

    public static function update(array $values): void
    {
        update_option(self::OPTION, array_merge(self::all(), $values), false);
    }

    /** @return int[] */
    public static function protected_ids(): array
    {
        return array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) self::get('protected_ids')))));
    }

    /** @return string[] */
    public static function lines(string $key): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) self::get($key)))));
    }

    public static function competitor_domains(): array
    {
        return array_values(array_unique(array_filter(array_map(static function ($d) {
            $d = strtolower(trim($d));
            $d = preg_replace('#^https?://#', '', $d);
            $d = preg_replace('#^www\.#', '', $d);
            return rtrim(explode('/', $d)[0], '.');
        }, self::lines('competitors')))));
    }

    public static function site_domain(): string
    {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        return preg_replace('#^www\.#', '', strtolower($host));
    }
}
