<?php

namespace SEOAgentApp\Agents;

use SEOAgentApp\App;
use SEOAgentApp\ChangeManager;
use SEOAgentApp\Db;
use SEOAgentApp\Llm;
use SEOAgentApp\Log;
use SEOAgentApp\Metrics;
use SEOAgentApp\Site;

/**
 * Learning loop: measure each change at 14 and 28 days against its baseline (relative to the
 * site-wide trend), undo changes that hurt, and distil the evidence into a per-site playbook.
 */
final class Evaluator
{
    public const AGENT = 'evaluator';

    public function __construct(private Site $site)
    {
    }

    public function run(): void
    {
        $this->earlyCheck();
        $this->finalVerdicts();
        $this->updatePlaybook();
    }

    private function measure(array $c, int $days): ?array
    {
        $base = json_decode((string) $c['baseline'], true);
        if (empty($base['page']) || empty($base['site'])) {
            return null;
        }
        $sid = $this->site->id();
        $afterPage = Metrics::window($sid, $c['url'], $days, 0);
        $afterSite = Metrics::window($sid, '', $days, 0);
        $pb = $base['page']['clicks'] / 28;
        $sb = $base['site']['clicks'] / 28;
        $ratio = $sb > 0 ? ($afterSite['clicks'] / $days) / $sb : 1;
        $expected = $pb * $ratio;
        $rel = $expected > 0 ? (($afterPage['clicks'] / $days) - $expected) / $expected : 0;
        return [
            'days' => $days, 'relative_change' => round($rel, 3),
            'clicks_before' => $base['page']['clicks'], 'clicks_after' => $afterPage['clicks'],
            'ctr_before' => $base['page']['ctr'], 'ctr_after' => $afterPage['ctr'],
            'position_before' => $base['page']['position'], 'position_after' => $afterPage['position'],
            'significant' => $base['page']['clicks'] >= 30,
        ];
    }

    private function earlyCheck(): void
    {
        if (!$this->site->config('auto_revert')) {
            return;
        }
        $lag = Metrics::LAG_DAYS;
        $rows = Db::all("SELECT * FROM changes WHERE site_id=? AND status='applied' AND evaluated_at IS NULL AND ref_type<>'image' AND applied_at <= ? AND applied_at > ?",
            [$this->site->id(), gmdate('Y-m-d H:i:s', time() - (14 + $lag) * 86400), gmdate('Y-m-d H:i:s', time() - (28 + $lag) * 86400)]);
        $threshold = (float) $this->site->config('revert_threshold_pct') / 100;
        $byUrl = [];
        foreach ($rows as $r) {
            $byUrl[$r['url']][] = $r;
        }
        foreach ($byUrl as $url => $changes) {
            $m = $this->measure($changes[0], 14);
            if (!$m || !$m['significant']) {
                continue;
            }
            $posWorse = $m['position_before'] !== null && $m['position_after'] !== null && $m['position_after'] - $m['position_before'] >= 2;
            if ($m['relative_change'] <= -$threshold && ($posWorse || $m['relative_change'] <= -2 * $threshold)) {
                foreach ($changes as $c) {
                    if (ChangeManager::revert($this->site, (int) $c['id'], sprintf('auto-undo: clicks %d%% vs trend after 14 days', round($m['relative_change'] * 100)))) {
                        Db::update('changes', ['outcome' => json_encode($m + ['verdict' => 'worse', 'auto_reverted' => true]), 'evaluated_at' => Db::now()], ['id' => $c['id']]);
                    }
                }
                Log::warn($this->site->id(), self::AGENT, 'Undid ' . count($changes) . " change(s) on $url after a measurable drop.");
            }
        }
    }

    private function finalVerdicts(): void
    {
        $rows = Db::all("SELECT * FROM changes WHERE site_id=? AND status='applied' AND evaluated_at IS NULL AND applied_at <= ? LIMIT 500",
            [$this->site->id(), gmdate('Y-m-d H:i:s', time() - (28 + Metrics::LAG_DAYS) * 86400)]);
        foreach ($rows as $r) {
            $m = $this->measure($r, 28);
            $verdict = !$m ? 'no_data' : (!$m['significant'] ? 'insufficient_data'
                : ($m['relative_change'] >= 0.1 ? 'improved' : ($m['relative_change'] <= -0.1 ? 'worse' : 'neutral')));
            Db::update('changes', ['outcome' => json_encode(($m ?? []) + ['verdict' => $verdict]), 'evaluated_at' => Db::now()], ['id' => $r['id']]);
        }
        if ($rows) {
            Log::info($this->site->id(), self::AGENT, 'Measured the results of ' . count($rows) . ' change(s).');
        }
    }

    private function updatePlaybook(): void
    {
        $sid = $this->site->id();
        $key = 'playbook_updated_' . $sid;
        $last = (int) (App::setting($key) ?? 0);
        if ($last > time() - 7 * 86400) {
            return;
        }
        $new = (int) Db::value("SELECT COUNT(*) FROM changes WHERE site_id=? AND evaluated_at > ? AND outcome NOT LIKE '%no_data%'", [$sid, gmdate('Y-m-d H:i:s', $last)]);
        if ($new < 8) {
            return;
        }
        $rows = Db::all("SELECT field, ref_type, substr(old_value,1,400) old_value, substr(new_value,1,400) new_value, reason, outcome
            FROM changes WHERE site_id=? AND evaluated_at IS NOT NULL AND outcome NOT LIKE '%no_data%' ORDER BY evaluated_at DESC LIMIT 120", [$sid]);
        foreach ($rows as &$r) {
            $r['outcome'] = json_decode((string) $r['outcome'], true);
        }
        $current = (string) (App::setting('playbook_' . $sid) ?? '');
        $out = (new Llm($this->site))->json('playbook',
            "SEO changes on this site and their measured results (relative_change = clicks vs the site-wide trend).\n\nCURRENT PLAYBOOK:\n"
            . ($current ?: '(empty)') . "\n\nRESULTS:\n" . json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nWrite an updated playbook: at most 20 short, specific, evidence-based lessons for this site. Keep supported lessons, drop contradicted ones, never claim what the data does not show.",
            ['type' => 'object', 'properties' => ['lessons' => ['type' => 'array', 'items' => ['type' => 'string']], 'summary' => ['type' => 'string']],
                'required' => ['lessons', 'summary'], 'additionalProperties' => false], 'high');
        if ($out && $out['lessons']) {
            App::setSetting('playbook_' . $sid, '- ' . implode("\n- ", array_slice($out['lessons'], 0, 20)));
            App::setSetting($key, time());
            Log::info($sid, self::AGENT, 'Playbook updated: ' . $out['summary']);
        }
    }
}
