<?php

namespace SEOAgent;

final class Log
{
    public static function info(string $agent, string $message, array $context = []): void
    {
        self::write('info', $agent, $message, $context);
    }

    public static function warn(string $agent, string $message, array $context = []): void
    {
        self::write('warn', $agent, $message, $context);
    }

    public static function error(string $agent, string $message, array $context = []): void
    {
        self::write('error', $agent, $message, $context);
    }

    private static function write(string $level, string $agent, string $message, array $context): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'seo_agent_log', [
            'created_at' => current_time('mysql', true),
            'level'      => $level,
            'agent'      => $agent,
            'message'    => mb_substr($message, 0, 2000),
            'context'    => $context ? wp_json_encode($context) : null,
        ]);
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::log(sprintf('[%s] %s: %s', strtoupper($level), $agent, $message));
        }
    }

    public static function prune(int $days = 90): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}seo_agent_log WHERE created_at < %s",
            gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
        ));
    }
}
