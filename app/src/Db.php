<?php

namespace SEOAgentApp;

use PDO;

/**
 * SQLite storage (app/data/seo-agent.sqlite). No database server needed.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $dir = App::dataDir();
        $pdo = new PDO('sqlite:' . $dir . '/seo-agent.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=10000; PRAGMA foreign_keys=ON;');
        self::$pdo = $pdo;
        self::migrate();
        return $pdo;
    }

    public static function all(string $sql, array $args = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $args = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        $row = $st->fetch();
        return $row ?: null;
    }

    public static function value(string $sql, array $args = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function exec(string $sql, array $args = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(',', $cols), implode(',', array_fill(0, count($cols), '?')));
        self::exec($sql, array_values($row));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $set, array $where): int
    {
        $s = implode(',', array_map(static fn ($c) => "$c=?", array_keys($set)));
        $w = implode(' AND ', array_map(static fn ($c) => "$c=?", array_keys($where)));
        return self::exec("UPDATE $table SET $s WHERE $w", array_merge(array_values($set), array_values($where)));
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function migrate(): void
    {
        $pdo = self::$pdo;
        $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT
);

-- One row per connected website.
CREATE TABLE IF NOT EXISTS sites (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain TEXT NOT NULL UNIQUE,
    base_url TEXT NOT NULL,
    platform TEXT NOT NULL,            -- wordpress | shopify | generic
    credentials TEXT,                  -- encrypted JSON
    config TEXT NOT NULL DEFAULT '{}', -- per-site settings JSON
    status TEXT NOT NULL DEFAULT 'paused', -- running | paused
    created_at TEXT NOT NULL,
    last_runs TEXT NOT NULL DEFAULT '{}'
);

-- Pages / products / collections known on each site.
CREATE TABLE IF NOT EXISTS pages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    url TEXT NOT NULL,
    ref_type TEXT NOT NULL DEFAULT '', -- connector object type (post, page, product, collection, category …)
    ref_id TEXT NOT NULL DEFAULT '',   -- connector object id
    title TEXT, meta_description TEXT, h1 TEXT, canonical TEXT, lang TEXT,
    status_code INTEGER, word_count INTEGER, simhash TEXT, noindex INTEGER DEFAULT 0,
    images_missing_alt INTEGER DEFAULT 0, schema_types TEXT, internal_links TEXT,
    last_crawled TEXT, last_optimized TEXT,
    UNIQUE(site_id, url)
);

-- Every change proposed or applied – the source of truth for undo.
CREATE TABLE IF NOT EXISTS changes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    ref_type TEXT NOT NULL, ref_id TEXT NOT NULL, url TEXT NOT NULL DEFAULT '',
    field TEXT NOT NULL, old_value TEXT, new_value TEXT, reason TEXT,
    agent TEXT NOT NULL DEFAULT '', risk TEXT NOT NULL DEFAULT 'low',
    status TEXT NOT NULL DEFAULT 'proposed', -- proposed | applied | reverted | rejected | stale | failed | recommended
    created_at TEXT NOT NULL, applied_at TEXT, reverted_at TEXT, approved INTEGER DEFAULT 0,
    baseline TEXT, outcome TEXT, evaluated_at TEXT, error TEXT
);
CREATE INDEX IF NOT EXISTS changes_site_status ON changes(site_id, status);

CREATE TABLE IF NOT EXISTS page_metrics (
    site_id INTEGER NOT NULL, day TEXT NOT NULL, source TEXT NOT NULL, url TEXT NOT NULL,
    clicks INTEGER NOT NULL DEFAULT 0, impressions INTEGER NOT NULL DEFAULT 0, position REAL NOT NULL DEFAULT 0,
    PRIMARY KEY(site_id, day, source, url)
);

CREATE TABLE IF NOT EXISTS queries (
    site_id INTEGER NOT NULL, source TEXT NOT NULL, url TEXT NOT NULL, query TEXT NOT NULL,
    clicks INTEGER NOT NULL DEFAULT 0, impressions INTEGER NOT NULL DEFAULT 0, position REAL NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS queries_site_url ON queries(site_id, url);

CREATE TABLE IF NOT EXISTS rankings (
    site_id INTEGER NOT NULL, day TEXT NOT NULL, keyword TEXT NOT NULL, domain TEXT NOT NULL,
    url TEXT NOT NULL DEFAULT '', position INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS rankings_site_kw ON rankings(site_id, keyword, day);

CREATE TABLE IF NOT EXISTS issues (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    url TEXT NOT NULL, type TEXT NOT NULL, severity TEXT NOT NULL DEFAULT 'medium',
    details TEXT, status TEXT NOT NULL DEFAULT 'open', first_seen TEXT NOT NULL, last_seen TEXT NOT NULL,
    UNIQUE(site_id, url, type)
);

CREATE TABLE IF NOT EXISTS competitor_pages (
    site_id INTEGER NOT NULL, domain TEXT NOT NULL, url TEXT NOT NULL,
    title TEXT, meta_description TEXT, h1 TEXT, headings TEXT, word_count INTEGER DEFAULT 0,
    schema_types TEXT, lastmod TEXT, first_seen TEXT NOT NULL, last_crawled TEXT NOT NULL,
    PRIMARY KEY(site_id, url)
);

CREATE TABLE IF NOT EXISTS insights (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    kind TEXT NOT NULL, title TEXT NOT NULL, body TEXT, priority INTEGER NOT NULL DEFAULT 3,
    status TEXT NOT NULL DEFAULT 'open', created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER, created_at TEXT NOT NULL, level TEXT NOT NULL, agent TEXT NOT NULL,
    message TEXT NOT NULL, context TEXT
);
CREATE INDEX IF NOT EXISTS log_site ON log(site_id, id);
SQL);
    }
}
