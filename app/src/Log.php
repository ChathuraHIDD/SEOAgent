<?php

namespace SEOAgentApp;

final class Log
{
    public static function info(?int $site, string $agent, string $message): void
    {
        self::write($site, 'info', $agent, $message);
    }

    public static function warn(?int $site, string $agent, string $message): void
    {
        self::write($site, 'warn', $agent, $message);
    }

    public static function error(?int $site, string $agent, string $message): void
    {
        self::write($site, 'error', $agent, $message);
    }

    private static function write(?int $site, string $level, string $agent, string $message): void
    {
        Db::insert('log', [
            'site_id' => $site, 'created_at' => Db::now(), 'level' => $level, 'agent' => $agent,
            'message' => mb_substr($message, 0, 2000),
        ]);
        if (PHP_SAPI === 'cli') {
            fwrite(STDOUT, sprintf("[%s] %s site=%s %s: %s\n", gmdate('H:i:s'), strtoupper($level), $site ?? '-', $agent, $message));
        }
    }

    public static function prune(int $days = 90): void
    {
        Db::exec('DELETE FROM log WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400)]);
    }
}
