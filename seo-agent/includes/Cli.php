<?php

namespace SEOAgent;

/**
 * Operate the SEO agent from the command line / a real server cron.
 *
 * ## EXAMPLES
 *
 *     # Recommended crontab entry for true 24/7 operation:
 *     # every 15 minutes: wp --path=/var/www/html seo-agent tick
 *
 *     wp seo-agent run audit
 *     wp seo-agent status
 *     wp seo-agent revert 42
 *     wp seo-agent revert-since 24
 */
final class Cli
{
    /**
     * Run every task that is due (what the scheduler does each hour).
     */
    public function tick(): void
    {
        Scheduler::tick();
        \WP_CLI::success('Tick complete.');
    }

    /**
     * Run one task now.
     *
     * <task>
     * : monitor | audit | optimize | evaluate | competitors | strategy | performance | housekeeping
     */
    public function run(array $args): void
    {
        $task = $args[0] ?? '';
        if (!isset(Scheduler::TASKS[$task])) {
            \WP_CLI::error('Unknown task. Choose one of: ' . implode(', ', array_keys(Scheduler::TASKS)));
        }
        Scheduler::run($task) ? \WP_CLI::success("$task finished.") : \WP_CLI::warning("$task did not complete (locked or failed – see the activity log).");
    }

    /**
     * Show agent status.
     */
    public function status(): void
    {
        global $wpdb;
        $s = Settings::all();
        $u = (new Llm())->usage();
        $counts = $wpdb->get_results("SELECT status, COUNT(*) n FROM {$wpdb->prefix}seo_agent_changes GROUP BY status", OBJECT_K);
        $items = [
            ['key' => 'enabled', 'value' => $s['enabled'] ? 'yes' : 'no'],
            ['key' => 'dry_run', 'value' => $s['dry_run'] ? 'yes' : 'no'],
            ['key' => 'auto_apply_tier', 'value' => $s['auto_apply_tier']],
            ['key' => 'seo_plugin', 'value' => SeoFields::provider()],
            ['key' => 'model', 'value' => $s['model']],
            ['key' => 'ai_calls_today', 'value' => $u['calls_today']],
            ['key' => 'ai_usd_month', 'value' => number_format($u['usd_month'], 2)],
        ];
        foreach (['proposed', 'applied', 'reverted', 'rejected', 'stale', 'failed'] as $st) {
            $items[] = ['key' => "changes_$st", 'value' => (int) ($counts[$st]->n ?? 0)];
        }
        foreach (get_option('seo_agent_last_run', []) as $task => $t) {
            $items[] = ['key' => "last_$task", 'value' => human_time_diff((int) $t) . ' ago'];
        }
        \WP_CLI\Utils\format_items('table', $items, ['key', 'value']);
    }

    /**
     * Undo one change.
     *
     * <id>
     * : Change ID from the change log.
     */
    public function revert(array $args): void
    {
        ChangeManager::revert((int) $args[0], 'undone via WP-CLI') ? \WP_CLI::success('Reverted.') : \WP_CLI::error('Could not revert.');
    }

    /**
     * Undo every change applied in the last N hours.
     *
     * <hours>
     * : Number of hours.
     *
     * @subcommand revert-since
     */
    public function revert_since(array $args): void
    {
        \WP_CLI::success(ChangeManager::revert_since(max(1, (int) $args[0])) . ' change(s) reverted.');
    }
}
