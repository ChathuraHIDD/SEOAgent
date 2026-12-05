<?php

namespace SEOAgent;

/**
 * Strategic insights and opportunities surfaced by the agents (shown on the dashboard).
 */
final class Insights
{
    public static function add(string $kind, string $title, string $body, int $priority = 3): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'seo_agent_insights';
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE title=%s AND status='open'", mb_substr($title, 0, 500)));
        if ($exists) {
            $wpdb->update($table, ['body' => $body, 'priority' => max(1, min(5, $priority))], ['id' => $exists]);
            return;
        }
        $wpdb->insert($table, [
            'kind'       => $kind,
            'title'      => mb_substr($title, 0, 500),
            'body'       => $body,
            'priority'   => max(1, min(5, $priority)),
            'status'     => 'open',
            'created_at' => current_time('mysql', true),
        ]);
    }

    public static function open(int $limit = 30): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}seo_agent_insights WHERE status='open' ORDER BY priority ASC, created_at DESC LIMIT %d",
            $limit
        ), ARRAY_A);
    }

    public static function dismiss(int $id): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'seo_agent_insights', ['status' => 'dismissed'], ['id' => $id]);
    }

    /** Insights older than 60 days expire automatically. */
    public static function expire(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}seo_agent_insights SET status='expired' WHERE status='open' AND created_at < %s",
            gmdate('Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS)
        ));
    }
}
