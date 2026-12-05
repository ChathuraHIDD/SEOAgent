<?php

namespace SEOAgent;

/**
 * Creates the plugin's tables and schedules its background work.
 */
final class Installer
{
    public const DB_VERSION = '1';

    public static function activate(): void
    {
        self::create_tables();
        Settings::install_defaults();
        Scheduler::schedule();
        update_option('seo_agent_db_version', self::DB_VERSION);
    }

    public static function deactivate(): void
    {
        Scheduler::unschedule();
    }

    public static function maybe_upgrade(): void
    {
        if (get_option('seo_agent_db_version') !== self::DB_VERSION) {
            self::create_tables();
            update_option('seo_agent_db_version', self::DB_VERSION);
        }
    }

    private static function create_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'seo_agent_';

        // Every change the agent proposes or makes. The single source of truth for undo.
        dbDelta("CREATE TABLE {$p}changes (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            object_type varchar(20) NOT NULL,
            object_id bigint(20) unsigned NOT NULL,
            url varchar(2048) NOT NULL DEFAULT '',
            field varchar(64) NOT NULL,
            old_value longtext NULL,
            new_value longtext NULL,
            reason text NULL,
            agent varchar(40) NOT NULL DEFAULT '',
            risk varchar(10) NOT NULL DEFAULT 'low',
            status varchar(20) NOT NULL DEFAULT 'proposed',
            created_at datetime NOT NULL,
            applied_at datetime NULL,
            reverted_at datetime NULL,
            decided_by bigint(20) unsigned NULL,
            baseline longtext NULL,
            outcome longtext NULL,
            evaluated_at datetime NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY object (object_type, object_id),
            KEY applied_at (applied_at)
        ) $c;");

        // Daily page-level search performance (from GSC / Bing).
        dbDelta("CREATE TABLE {$p}page_metrics (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            day date NOT NULL,
            source varchar(10) NOT NULL,
            url varchar(700) NOT NULL,
            clicks int(11) NOT NULL DEFAULT 0,
            impressions int(11) NOT NULL DEFAULT 0,
            position float NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY day_source_url (day, source, url(500)),
            KEY url (url(191))
        ) $c;");

        // Latest 28-day query x page snapshot – the agent's view of "what people search for".
        dbDelta("CREATE TABLE {$p}queries (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source varchar(10) NOT NULL,
            url varchar(700) NOT NULL,
            query varchar(500) NOT NULL,
            clicks int(11) NOT NULL DEFAULT 0,
            impressions int(11) NOT NULL DEFAULT 0,
            position float NOT NULL DEFAULT 0,
            snapshot date NOT NULL,
            PRIMARY KEY  (id),
            KEY url (url(191)),
            KEY query (query(191))
        ) $c;");

        // Tracked keyword rankings for us and competitors (from SERP API).
        dbDelta("CREATE TABLE {$p}rankings (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            day date NOT NULL,
            keyword varchar(500) NOT NULL,
            domain varchar(255) NOT NULL,
            url varchar(2048) NOT NULL DEFAULT '',
            position int(11) NOT NULL,
            PRIMARY KEY  (id),
            KEY keyword_day (keyword(191), day),
            KEY domain (domain)
        ) $c;");

        // Technical / on-page issues found by the auditor.
        dbDelta("CREATE TABLE {$p}issues (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            object_type varchar(20) NOT NULL,
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            url varchar(2048) NOT NULL DEFAULT '',
            type varchar(64) NOT NULL,
            severity varchar(10) NOT NULL DEFAULT 'medium',
            details text NULL,
            status varchar(20) NOT NULL DEFAULT 'open',
            first_seen datetime NOT NULL,
            last_seen datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq (object_type, object_id, type),
            KEY status (status)
        ) $c;");

        // Competitor page snapshots.
        dbDelta("CREATE TABLE {$p}competitor_pages (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            domain varchar(255) NOT NULL,
            url varchar(700) NOT NULL,
            title text NULL,
            meta_description text NULL,
            h1 text NULL,
            headings longtext NULL,
            word_count int(11) NOT NULL DEFAULT 0,
            schema_types varchar(500) NOT NULL DEFAULT '',
            lastmod varchar(40) NOT NULL DEFAULT '',
            first_seen datetime NOT NULL,
            last_crawled datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url (url(500)),
            KEY domain (domain)
        ) $c;");

        // Strategy items: opportunities and insights produced by the strategist.
        dbDelta("CREATE TABLE {$p}insights (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(40) NOT NULL,
            title varchar(500) NOT NULL,
            body longtext NULL,
            priority tinyint(4) NOT NULL DEFAULT 3,
            status varchar(20) NOT NULL DEFAULT 'open',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status (status)
        ) $c;");

        // Activity log.
        dbDelta("CREATE TABLE {$p}log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            level varchar(10) NOT NULL,
            agent varchar(40) NOT NULL,
            message text NOT NULL,
            context longtext NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) $c;");
    }
}
