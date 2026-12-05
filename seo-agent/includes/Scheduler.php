<?php

namespace SEOAgent;

/**
 * The agent's heartbeat. One hourly WP-Cron tick decides which specialist agents are due.
 *
 * WP-Cron only fires on page views. For true 24/7 operation, add a real cron job:
 *   * /15 * * * *  wp --path=/var/www/html seo-agent tick
 * or hit https://example.com/wp-cron.php every 15 minutes and set DISABLE_WP_CRON.
 */
final class Scheduler
{
    public const HOOK = 'seo_agent_tick';

    /** task => interval in seconds */
    public const TASKS = [
        'monitor'    => DAY_IN_SECONDS,        // pull GSC / Bing data, detect drops
        'audit'      => 6 * HOUR_IN_SECONDS,   // technical crawl, chunked
        'optimize'   => 3 * HOUR_IN_SECONDS,   // pick pages, improve them
        'evaluate'   => DAY_IN_SECONDS,        // measure past changes, auto-revert, learn
        'competitors'=> WEEK_IN_SECONDS,       // SERP + competitor crawl
        'strategy'   => WEEK_IN_SECONDS,       // content gaps, keyword strategy, playbook
        'performance'=> WEEK_IN_SECONDS,       // PageSpeed / Core Web Vitals
        'housekeeping'=> DAY_IN_SECONDS,
    ];

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'tick']);
        add_action('seo_agent_run_task', [self::class, 'run']); // "Run now" from the dashboard
        if (!wp_next_scheduled(self::HOOK)) {
            self::schedule();
        }
    }

    public static function schedule(): void
    {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 60, 'hourly', self::HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    /** Run every task that is due. Safe to call often. */
    public static function tick(): void
    {
        if (!Settings::get('enabled')) {
            return;
        }
        $last = get_option('seo_agent_last_run', []);
        foreach (self::TASKS as $task => $interval) {
            if (time() - (int) ($last[$task] ?? 0) >= $interval) {
                self::run($task);
                $last = get_option('seo_agent_last_run', []);
            }
        }
    }

    /** Run one task now, with a lock so overlapping cron runs never collide. */
    public static function run(string $task): bool
    {
        if (!isset(self::TASKS[$task])) {
            return false;
        }
        $lock = 'seo_agent_lock_' . $task;
        if (get_transient($lock)) {
            return false;
        }
        set_transient($lock, 1, 2 * HOUR_IN_SECONDS);

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        ignore_user_abort(true);

        try {
            match ($task) {
                'monitor'      => (new Agents\Monitor())->run(),
                'audit'        => (new Agents\Auditor())->run(),
                'optimize'     => (new Agents\Optimizer())->run(),
                'evaluate'     => (new Agents\Evaluator())->run(),
                'competitors'  => (new Agents\CompetitorAnalyst())->run(),
                'strategy'     => (new Agents\Strategist())->run(),
                'performance'  => (new Agents\PerformanceMonitor())->run(),
                'housekeeping' => Log::prune(),
            };
            $ok = true;
        } catch (\Throwable $e) {
            Log::error($task, 'Task failed: ' . $e->getMessage(), ['trace' => mb_substr($e->getTraceAsString(), 0, 3000)]);
            $ok = false;
        } finally {
            $last = get_option('seo_agent_last_run', []);
            $last[$task] = time();
            update_option('seo_agent_last_run', $last, false);
            delete_transient($lock);
        }
        return $ok;
    }
}
