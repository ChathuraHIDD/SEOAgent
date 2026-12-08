<?php

namespace SEOAgentApp;

/**
 * Open / resolved issues per site and URL, plus strategic insights.
 */
final class Issues
{
    public static function set(int $site, string $url, string $type, string $severity, bool $present, string $details = ''): void
    {
        if ($present) {
            $now = Db::now();
            Db::exec("INSERT INTO issues(site_id, url, type, severity, details, status, first_seen, last_seen)
                      VALUES(?,?,?,?,?,'open',?,?)
                      ON CONFLICT(site_id, url, type) DO UPDATE SET severity=excluded.severity, details=excluded.details,
                        status='open', last_seen=excluded.last_seen,
                        first_seen=CASE WHEN issues.status='open' THEN issues.first_seen ELSE excluded.first_seen END",
                [$site, $url, $type, $severity, mb_substr($details, 0, 2000), $now, $now]);
        } else {
            Db::exec("UPDATE issues SET status='resolved' WHERE site_id=? AND url=? AND type=? AND status='open'", [$site, $url, $type]);
        }
    }

    public static function forUrl(int $site, string $url): array
    {
        return Db::all("SELECT type, severity, details FROM issues WHERE site_id=? AND url=? AND status='open'", [$site, $url]);
    }

    public static function counts(int $site): array
    {
        $out = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach (Db::all("SELECT severity, COUNT(*) n FROM issues WHERE site_id=? AND status='open' GROUP BY severity", [$site]) as $r) {
            $out[$r['severity']] = (int) $r['n'];
        }
        return $out;
    }

    public static function insight(int $site, string $kind, string $title, string $body, int $priority = 3): void
    {
        $title = mb_substr($title, 0, 500);
        $priority = max(1, min(5, $priority));
        $id = Db::value("SELECT id FROM insights WHERE site_id=? AND title=? AND status='open'", [$site, $title]);
        if ($id) {
            Db::update('insights', ['body' => $body, 'priority' => $priority], ['id' => $id]);
            return;
        }
        Db::insert('insights', ['site_id' => $site, 'kind' => $kind, 'title' => $title, 'body' => $body, 'priority' => $priority, 'status' => 'open', 'created_at' => Db::now()]);
    }

    public static function expireInsights(int $site): void
    {
        Db::exec("UPDATE insights SET status='expired' WHERE site_id=? AND status='open' AND created_at < ?", [$site, gmdate('Y-m-d H:i:s', time() - 60 * 86400)]);
    }
}
