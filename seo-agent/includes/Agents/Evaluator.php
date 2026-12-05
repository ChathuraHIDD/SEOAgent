<?php

namespace SEOAgent\Agents;

use SEOAgent\ChangeManager;
use SEOAgent\Llm;
use SEOAgent\Log;
use SEOAgent\Metrics;
use SEOAgent\Settings;

/**
 * Closes the loop: measures every applied change against its baseline (adjusted for the
 * site-wide trend), rolls back changes that hurt, and distils the results into a
 * "playbook" of lessons that is fed into every future optimisation prompt.
 */
final class Evaluator
{
    public const AGENT = 'evaluator';
    private const EARLY_DAYS = 14;   // safety check for auto-revert
    private const FINAL_DAYS = 28;   // final verdict
    private const MIN_BASELINE_CLICKS = 30;

    public function run(): void
    {
        $this->early_safety_check();
        $this->final_evaluation();
        $this->update_playbook();
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'seo_agent_changes';
    }

    /**
     * Compare per-day clicks after the change with per-day clicks before it,
     * divided by the same ratio for the whole site (seasonality / algorithm-wide moves).
     */
    private function measure(array $change, int $days): ?array
    {
        $base = json_decode((string) $change['baseline'], true);
        if (!is_array($base) || empty($base['page']) || empty($base['site'])) {
            return null;
        }
        $after_page = Metrics::window((string) $change['url'], $days, 0);
        $after_site = Metrics::window('', $days, 0);

        $per_day = static fn (array $w, int $d) => $d > 0 ? $w['clicks'] / $d : 0;
        $page_before = $per_day($base['page'], 28);
        $site_before = $per_day($base['site'], 28);
        $page_after = $per_day($after_page, $days);
        $site_after = $per_day($after_site, $days);

        $site_ratio = $site_before > 0 ? $site_after / $site_before : 1;
        $expected = $page_before * $site_ratio;
        $rel = $expected > 0 ? ($page_after - $expected) / $expected : 0;

        return [
            'days'             => $days,
            'clicks_before'    => $base['page']['clicks'],
            'clicks_after'     => $after_page['clicks'],
            'relative_change'  => round($rel, 3),        // vs. site trend
            'ctr_before'       => $base['page']['ctr'],
            'ctr_after'        => $after_page['ctr'],
            'position_before'  => $base['page']['position'],
            'position_after'   => $after_page['position'],
            'impressions_before' => $base['page']['impressions'],
            'impressions_after'  => $after_page['impressions'],
            'significant'      => $base['page']['clicks'] >= self::MIN_BASELINE_CLICKS,
        ];
    }

    private function early_safety_check(): void
    {
        if (!Settings::get('auto_revert')) {
            return;
        }
        global $wpdb;
        $cutoff_new = gmdate('Y-m-d H:i:s', time() - (self::EARLY_DAYS + Metrics::LAG_DAYS) * DAY_IN_SECONDS);
        $cutoff_old = gmdate('Y-m-d H:i:s', time() - (self::FINAL_DAYS + Metrics::LAG_DAYS) * DAY_IN_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE status='applied' AND evaluated_at IS NULL
             AND applied_at <= %s AND applied_at > %s AND object_type <> 'attachment'",
            $cutoff_new, $cutoff_old
        ), ARRAY_A);

        $threshold = (float) Settings::get('revert_threshold_pct', 20) / 100;
        $by_url = [];
        foreach ($rows as $r) {
            $by_url[$r['url']][] = $r;
        }
        foreach ($by_url as $url => $changes) {
            $m = $this->measure($changes[0], self::EARLY_DAYS);
            if (!$m || !$m['significant']) {
                continue;
            }
            $pos_worse = $m['position_before'] !== null && $m['position_after'] !== null && $m['position_after'] - $m['position_before'] >= 2;
            if ($m['relative_change'] <= -$threshold && ($pos_worse || $m['relative_change'] <= -2 * $threshold)) {
                foreach ($changes as $c) {
                    // Changes made together on one page can't be told apart, so roll them back together.
                    if (ChangeManager::revert((int) $c['id'], sprintf('auto-revert: clicks %d%% vs trend after %d days', round($m['relative_change'] * 100), self::EARLY_DAYS))) {
                        $wpdb->update(self::table(), [
                            'outcome'      => wp_json_encode($m + ['verdict' => 'worse', 'auto_reverted' => true]),
                            'evaluated_at' => current_time('mysql', true),
                        ], ['id' => $c['id']]);
                    }
                }
                Log::warn(self::AGENT, "Rolled back " . count($changes) . " change(s) on $url after a measurable drop.");
            }
        }
    }

    private function final_evaluation(): void
    {
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - (self::FINAL_DAYS + Metrics::LAG_DAYS) * DAY_IN_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE status='applied' AND evaluated_at IS NULL AND applied_at <= %s LIMIT 500",
            $cutoff
        ), ARRAY_A);
        $n = 0;
        foreach ($rows as $r) {
            $m = $this->measure($r, self::FINAL_DAYS);
            if (!$m) {
                $wpdb->update(self::table(), ['evaluated_at' => current_time('mysql', true), 'outcome' => wp_json_encode(['verdict' => 'no_data'])], ['id' => $r['id']]);
                continue;
            }
            $verdict = !$m['significant'] ? 'insufficient_data'
                : ($m['relative_change'] >= 0.1 ? 'improved' : ($m['relative_change'] <= -0.1 ? 'worse' : 'neutral'));
            $wpdb->update(self::table(), [
                'outcome'      => wp_json_encode($m + ['verdict' => $verdict]),
                'evaluated_at' => current_time('mysql', true),
            ], ['id' => $r['id']]);
            $n++;
        }
        if ($n) {
            Log::info(self::AGENT, "Evaluated $n change(s) after " . self::FINAL_DAYS . ' days.');
        }
    }

    /** Re-learn the playbook when enough new evidence exists (at most weekly). */
    private function update_playbook(): void
    {
        global $wpdb;
        $last = (int) get_option('seo_agent_playbook_updated', 0);
        if ($last > time() - WEEK_IN_SECONDS) {
            return;
        }
        $new = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() . " WHERE evaluated_at > %s AND outcome NOT LIKE %s",
            gmdate('Y-m-d H:i:s', $last), '%no_data%'
        ));
        if ($new < 8) {
            return;
        }
        $rows = $wpdb->get_results(
            'SELECT field, object_type, LEFT(old_value, 400) old_value, LEFT(new_value, 400) new_value, reason, outcome
             FROM ' . self::table() . " WHERE evaluated_at IS NOT NULL AND outcome NOT LIKE '%no_data%'
             ORDER BY evaluated_at DESC LIMIT 120",
            ARRAY_A
        );
        foreach ($rows as &$r) {
            $r['outcome'] = json_decode((string) $r['outcome'], true);
        }

        $prompt = "Below are SEO changes made on this site and their measured results after 2–4 weeks "
            . "(relative_change is the change in clicks versus the site-wide trend; 'insufficient_data' means too little traffic to judge).\n\n"
            . "CURRENT PLAYBOOK:\n" . (get_option('seo_agent_playbook', '') ?: '(empty)') . "\n\n"
            . "RESULTS (JSON):\n" . wp_json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
            . "Write an updated playbook: at most 20 short, specific, evidence-based lessons for this particular site "
            . "(e.g. which title patterns lifted CTR, which kinds of rewrites hurt, which page types respond to FAQs). "
            . "Keep lessons from the current playbook that are still supported; drop ones the evidence contradicts. "
            . "Do not state lessons the data does not support.";

        $out = (new Llm())->json('playbook', $prompt, [
            'type' => 'object',
            'properties' => [
                'lessons' => ['type' => 'array', 'items' => ['type' => 'string']],
                'summary' => ['type' => 'string'],
            ],
            'required' => ['lessons', 'summary'],
            'additionalProperties' => false,
        ], 'high');

        if ($out && $out['lessons']) {
            update_option('seo_agent_playbook', '- ' . implode("\n- ", array_slice($out['lessons'], 0, 20)), false);
            update_option('seo_agent_playbook_updated', time(), false);
            Log::info(self::AGENT, 'Playbook updated: ' . $out['summary']);
        }
    }
}
