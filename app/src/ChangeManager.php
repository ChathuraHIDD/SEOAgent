<?php

namespace SEOAgentApp;

/**
 * Every modification goes through here: validate → record original → apply or queue → undo.
 *
 * Statuses: proposed (awaiting approval) · applied · reverted · rejected · stale (site edited meanwhile)
 *           failed (site refused the write) · recommended (site is read-only for this field)
 */
final class ChangeManager
{
    public const RISK = [
        'alt_text'         => 'low',
        'meta_description' => 'low',
        'seo_title'        => 'medium',
        'excerpt'          => 'medium',
        'title'            => 'high',
        'content'          => 'high',
    ];
    private const TIER = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];

    /**
     * @param array $state current values as returned by Connector::read() (used for the original value)
     * @return int|null change id, or null when rejected by a safeguard / no-op
     */
    public static function propose(Site $site, string $refType, string $refId, string $url, string $field, string $newValue, array $state, string $reason, string $agent): ?int
    {
        if ($site->isProtected($url)) {
            return null;
        }
        $newValue = self::sanitize($field, $newValue);
        $display = (string) ($field === 'alt_text' ? ($state['alt_text'] ?? '') : ($state[$field] ?? ''));
        // Undo must restore the stored value, which can differ from what is displayed (e.g. an SEO plugin's template).
        $original = (string) ($state[$field . '_raw'] ?? $display);
        if ($newValue === null || trim($newValue) === trim($display)) {
            return null;
        }
        if ($problem = self::validate($site, $field, $newValue, $display)) {
            Log::warn($site->id(), $agent, "Rejected $field change for $url: $problem");
            return null;
        }

        $cooldown = gmdate('Y-m-d H:i:s', time() - (int) $site->config('page_cooldown_days') * 86400);
        $busy = (int) Db::value(
            "SELECT COUNT(*) FROM changes WHERE site_id=? AND ref_type=? AND ref_id=? AND field=?
             AND (status IN ('proposed','recommended') OR (status='applied' AND applied_at > ?))",
            [$site->id(), $refType, $refId, $field, $cooldown]
        );
        if ($busy) {
            return null;
        }

        $connector = $site->connector();
        $risk = self::RISK[$field] ?? 'high';
        $status = $connector->writable($refType === 'image' ? 'image' : $refType, $field) ? 'proposed' : 'recommended';
        $id = Db::insert('changes', [
            'site_id' => $site->id(), 'ref_type' => $refType, 'ref_id' => $refId, 'url' => $url, 'field' => $field,
            'old_value' => $original, 'new_value' => $newValue, 'reason' => mb_substr($reason, 0, 2000),
            'agent' => $agent, 'risk' => $risk, 'status' => $status, 'created_at' => Db::now(),
        ]);
        if ($status === 'proposed' && self::mayAutoApply($site, $risk)) {
            self::apply($site, $id, false);
        }
        return $id;
    }

    private static function mayAutoApply(Site $site, string $risk): bool
    {
        if (!$site->running() || $site->config('dry_run')) {
            return false;
        }
        if ((self::TIER[$risk] ?? 3) > (self::TIER[$site->config('auto_apply_tier')] ?? 0)) {
            return false;
        }
        return self::autoAppliedToday($site) < (int) $site->config('max_auto_changes_day');
    }

    public static function autoAppliedToday(Site $site): int
    {
        return (int) Db::value("SELECT COUNT(*) FROM changes WHERE site_id=? AND approved=0 AND applied_at >= ?", [$site->id(), gmdate('Y-m-d 00:00:00')]);
    }

    public static function get(int $id): ?array
    {
        return Db::one('SELECT * FROM changes WHERE id=?', [$id]);
    }

    public static function apply(Site $site, int $id, bool $approvedByUser): bool
    {
        $c = self::get($id);
        if (!$c || (int) $c['site_id'] !== $site->id() || $c['status'] !== 'proposed') {
            return false;
        }
        $connector = $site->connector();

        // Don't overwrite edits a person made after the proposal.
        $now = $c['ref_type'] === 'image' ? null : $connector->read($c['ref_type'], $c['ref_id']);
        if ($now !== null) {
            $current = (string) ($now[$c['field'] . '_raw'] ?? $now[$c['field']] ?? '');
            if (trim(Text::plain($current)) !== trim(Text::plain((string) $c['old_value'])) && $c['field'] !== 'seo_title' && $c['field'] !== 'meta_description') {
                Db::update('changes', ['status' => 'stale'], ['id' => $id]);
                Log::info($site->id(), 'changes', "Change #$id is stale (edited on the site since it was proposed); skipped.");
                return false;
            }
        }

        $result = $connector->write($c['ref_type'], $c['ref_id'], $c['field'], (string) $c['new_value']);
        if ($result !== true) {
            Db::update('changes', ['status' => 'failed', 'error' => mb_substr((string) $result, 0, 1000)], ['id' => $id]);
            Log::error($site->id(), 'changes', "Could not apply change #$id ({$c['field']} on {$c['url']}): $result");
            return false;
        }
        Db::update('changes', [
            'status' => 'applied', 'applied_at' => Db::now(), 'approved' => $approvedByUser ? 1 : 0,
            'baseline' => json_encode(['page' => Metrics::window($site->id(), $c['url'], 28, 0), 'site' => Metrics::window($site->id(), '', 28, 0)]),
        ], ['id' => $id]);
        Log::info($site->id(), $c['agent'] ?: 'changes', sprintf('Applied %s on %s (%s risk)%s', $c['field'], $c['url'], $c['risk'], $approvedByUser ? ' – approved' : ''));
        return true;
    }

    public static function reject(Site $site, int $id): void
    {
        Db::exec("UPDATE changes SET status='rejected' WHERE id=? AND site_id=? AND status IN ('proposed','recommended')", [$id, $site->id()]);
    }

    /** Mark a recommendation as done by hand (read-only sites). */
    public static function markDone(Site $site, int $id): void
    {
        Db::exec("UPDATE changes SET status='applied', applied_at=?, approved=1,
                  baseline=? WHERE id=? AND site_id=? AND status='recommended'",
            [Db::now(), json_encode(['page' => Metrics::window($site->id(), (string) Db::value('SELECT url FROM changes WHERE id=?', [$id]), 28, 0), 'site' => Metrics::window($site->id(), '', 28, 0)]), $id, $site->id()]);
    }

    public static function revert(Site $site, int $id, string $why = 'manual'): bool
    {
        $c = self::get($id);
        if (!$c || (int) $c['site_id'] !== $site->id() || $c['status'] !== 'applied') {
            return false;
        }
        $connector = $site->connector();
        if ($connector->writable($c['ref_type'], $c['field'])) {
            $result = $connector->write($c['ref_type'], $c['ref_id'], $c['field'], (string) $c['old_value']);
            if ($result !== true) {
                Log::error($site->id(), 'changes', "Undo of #$id failed: $result");
                return false;
            }
        }
        Db::update('changes', ['status' => 'reverted', 'reverted_at' => Db::now()], ['id' => $id]);
        Log::info($site->id(), 'changes', "Reverted change #$id ({$c['field']} on {$c['url']}): $why");
        return true;
    }

    public static function revertSince(Site $site, int $hours): int
    {
        $n = 0;
        foreach (Db::all("SELECT id FROM changes WHERE site_id=? AND status='applied' AND applied_at >= ? ORDER BY id DESC",
            [$site->id(), gmdate('Y-m-d H:i:s', time() - $hours * 3600)]) as $r) {
            $n += self::revert($site, (int) $r['id'], "bulk undo of last {$hours}h") ? 1 : 0;
        }
        return $n;
    }

    // ---- validation -------------------------------------------------------------------

    public static function sanitize(string $field, string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        return match ($field) {
            'seo_title', 'meta_description', 'alt_text', 'title' => Text::clean($v),
            'excerpt', 'content' => self::safeHtml($v),
            default => $v,
        };
    }

    /** Strip anything executable from AI-written HTML. */
    private static function safeHtml(string $html): string
    {
        $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<(script|iframe|object|embed)\b[^>]*/?>#i', '', $html);
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        return preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1="#"', $html);
    }

    public static function validate(Site $site, string $field, string $new, string $old): ?string
    {
        $len = mb_strlen($new);
        foreach (array_filter(array_map('trim', explode(',', (string) $site->config('banned_phrases')))) as $phrase) {
            if (stripos(Text::plain($new), $phrase) !== false && stripos($old, $phrase) === false) {
                return "contains banned phrase \"$phrase\"";
            }
        }
        switch ($field) {
            case 'seo_title':
                return ($len < 15 || $len > 70) ? "title length $len outside 15–70" : null;
            case 'meta_description':
                return ($len < 70 || $len > 170) ? "description length $len outside 70–170" : null;
            case 'alt_text':
                return ($len < 3 || $len > 150) ? "alt text length $len outside 3–150" : null;
            case 'title':
                return ($len < 3 || $len > 150) ? "heading length $len outside 3–150" : null;
            case 'content':
            case 'excerpt':
                $ow = Text::words($old);
                $nw = Text::words($new);
                if ($ow > 50 && $nw < $ow * 0.6) {
                    return "rewrite removes too much content ($ow → $nw words)";
                }
                foreach (['/<a\s[^>]*href=/i' => 'links', '/<img\s/i' => 'images'] as $re => $what) {
                    if (preg_match_all($re, $new) < preg_match_all($re, $old)) {
                        return "rewrite drops existing $what";
                    }
                }
                return null;
        }
        return null;
    }
}
