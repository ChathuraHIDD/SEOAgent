<?php

namespace SEOAgentApp;

/**
 * Runs each site's agents on their own schedule. Called every few minutes by the worker.
 */
final class Scheduler
{
    /** task => interval in seconds (order = run order) */
    public const TASKS = [
        'audit'       => 6 * 3600,
        'monitor'     => 24 * 3600,
        'optimize'    => 3 * 3600,
        'evaluate'    => 24 * 3600,
        'competitors' => 7 * 86400,
        'strategy'    => 7 * 86400,
        'performance' => 7 * 86400,
    ];

    public const LABELS = [
        'audit'       => 'Technical audit',
        'monitor'     => 'Rankings & traffic',
        'optimize'    => 'Optimise pages',
        'evaluate'    => 'Measure & learn',
        'competitors' => 'Competitors',
        'strategy'    => 'Strategy & content',
        'performance' => 'Page speed',
    ];

    public static function tick(): void
    {
        foreach (Site::all() as $site) {
            if (!$site->running()) {
                continue;
            }
            $last = $site->lastRuns();
            foreach (self::TASKS as $task => $interval) {
                if (time() - (int) ($last[$task] ?? 0) >= $interval) {
                    self::run($site, $task);
                }
            }
        }
        if ((int) (App::setting('last_prune') ?? 0) < time() - 86400) {
            Log::prune();
            App::setSetting('last_prune', time());
        }
    }

    public static function run(Site $site, string $task): bool
    {
        if (!isset(self::TASKS[$task])) {
            return false;
        }
        $lockFile = App::dataDir() . "/lock-{$site->id()}-$task";
        $fh = fopen($lockFile, 'c');
        if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
            return false; // already running
        }
        @set_time_limit(0);
        $ok = true;
        try {
            match ($task) {
                'audit'       => (new Agents\Auditor($site))->run(),
                'monitor'     => (new Agents\Monitor($site))->run(),
                'optimize'    => (new Agents\Optimizer($site))->run(),
                'evaluate'    => (new Agents\Evaluator($site))->run(),
                'competitors' => (new Agents\Competitors($site))->run(),
                'strategy'    => (new Agents\Strategist($site))->run(),
                'performance' => (new Agents\Performance($site))->run(),
            };
        } catch (\Throwable $e) {
            $ok = false;
            Log::error($site->id(), $task, 'Failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            $site->markRun($task);
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        return $ok;
    }

    /** Run tasks in a detached background process so web requests return immediately. */
    public static function spawn(int $siteId, string $what = 'kick'): void
    {
        $php = PHP_BINARY && !str_contains(PHP_BINARY, 'fpm') ? PHP_BINARY : 'php';
        $cmd = sprintf('%s %s %s %d > /dev/null 2>&1 &', escapeshellarg($php), escapeshellarg(App::root() . '/bin/agent'), escapeshellarg($what), $siteId);
        exec($cmd);
    }
}
