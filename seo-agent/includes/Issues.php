<?php

namespace SEOAgent;

/**
 * Open / resolved technical and on-page issues.
 */
final class Issues
{
    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'seo_agent_issues';
    }

    public static function open(string $object_type, int $object_id, string $url, string $type, string $severity, string $details): void
    {
        global $wpdb;
        $now = current_time('mysql', true);
        // URL-only issues (object_id 0) are keyed by a stable hash of the URL.
        if ($object_id === 0) {
            $object_id = (int) sprintf('%u', crc32($url));
        }
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . self::table() . ' (object_type, object_id, url, type, severity, details, status, first_seen, last_seen)
             VALUES (%s,%d,%s,%s,%s,%s,\'open\',%s,%s)
             ON DUPLICATE KEY UPDATE severity=VALUES(severity), details=VALUES(details), url=VALUES(url), status=\'open\', last_seen=VALUES(last_seen)',
            $object_type, $object_id, $url, $type, $severity, mb_substr($details, 0, 2000), $now, $now
        ));
    }

    public static function resolve(string $object_type, int $object_id, string $type): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['status' => 'resolved'], ['object_type' => $object_type, 'object_id' => $object_id, 'type' => $type, 'status' => 'open']);
    }

    public static function resolve_url(string $url, string $type): void
    {
        self::resolve('url', (int) sprintf('%u', crc32($url)), $type);
    }

    public static function for_object(string $object_type, int $object_id): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT type, severity, details FROM ' . self::table() . " WHERE object_type=%s AND object_id=%d AND status='open'",
            $object_type, $object_id
        ), ARRAY_A);
    }

    public static function counts(): array
    {
        global $wpdb;
        return $wpdb->get_results("SELECT severity, COUNT(*) n FROM " . self::table() . " WHERE status='open' GROUP BY severity", OBJECT_K);
    }
}
