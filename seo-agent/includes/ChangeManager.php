<?php

namespace SEOAgent;

/**
 * Every modification the agent makes goes through here.
 *
 *  propose()  -> validates, records the old value, then either applies immediately
 *                (risk tier within the autonomy setting) or queues it for approval.
 *  apply()    -> writes the new value, stores a performance baseline, pings IndexNow.
 *  revert()   -> restores the exact old value.
 *
 * Safeguards: kill switch, dry-run, protected pages, daily auto-change cap,
 * per-field cooldown, value validation, and only one pending change per field.
 */
final class ChangeManager
{
    /** Default risk tier for each field. */
    public const RISK = [
        'alt_text'         => 'low',
        'meta_description' => 'low',
        'focus_keyword'    => 'low',
        'faq'              => 'low',
        'related'          => 'low',
        'seo_title'        => 'medium',
        'excerpt'          => 'medium',
        'term_description' => 'medium',
        'post_title'       => 'high',
        'content'          => 'high',
        'slug'             => 'high',
    ];

    private const TIER_ORDER = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'seo_agent_changes';
    }

    /**
     * @return int|null change id, or null when rejected by a safeguard
     */
    public static function propose(string $type, int $id, string $field, string $new_value, string $reason, string $agent): ?int
    {
        global $wpdb;

        if (!in_array($field, SeoFields::FIELDS, true)) {
            return null;
        }
        $owner_id = $type === 'attachment' ? (int) wp_get_post_parent_id($id) : $id;
        if ($type !== 'term' && (in_array($id, Settings::protected_ids(), true) || in_array($owner_id, Settings::protected_ids(), true))) {
            return null;
        }

        $new_value = self::sanitize($field, $new_value);
        $old_value = SeoFields::get($type, $id, $field);
        if ($new_value === null || trim($new_value) === trim($old_value)) {
            return null;
        }
        $problem = self::validate($field, $new_value, $old_value);
        if ($problem) {
            Log::warn($agent, "Rejected $field change for $type #$id: $problem");
            return null;
        }

        // Only one open proposal per object/field, and respect the cooldown after an applied change.
        $cooldown = gmdate('Y-m-d H:i:s', time() - (int) Settings::get('page_cooldown_days', 21) * DAY_IN_SECONDS);
        $busy = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() . " WHERE object_type=%s AND object_id=%d AND field=%s
             AND (status='proposed' OR (status='applied' AND applied_at > %s))",
            $type, $id, $field, $cooldown
        ));
        if ((int) $busy > 0) {
            return null;
        }

        $risk = self::RISK[$field] ?? 'high';
        $wpdb->insert(self::table(), [
            'object_type' => $type,
            'object_id'   => $id,
            'url'         => SeoFields::url($type, $type === 'attachment' && $owner_id ? $owner_id : $id),
            'field'       => $field,
            'old_value'   => $old_value,
            'new_value'   => $new_value,
            'reason'      => mb_substr($reason, 0, 2000),
            'agent'       => $agent,
            'risk'        => $risk,
            'status'      => 'proposed',
            'created_at'  => current_time('mysql', true),
        ]);
        $change_id = (int) $wpdb->insert_id;

        if (self::may_auto_apply($risk)) {
            self::apply($change_id);
        }
        return $change_id;
    }

    private static function may_auto_apply(string $risk): bool
    {
        if (!Settings::get('enabled') || Settings::get('dry_run')) {
            return false;
        }
        $tier = (string) Settings::get('auto_apply_tier', 'low');
        if ((self::TIER_ORDER[$risk] ?? 3) > (self::TIER_ORDER[$tier] ?? 0)) {
            return false;
        }
        return self::auto_applied_today() < (int) Settings::get('max_auto_changes_day', 40);
    }

    public static function auto_applied_today(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() . " WHERE decided_by IS NULL AND applied_at >= %s",
            gmdate('Y-m-d 00:00:00')
        ));
    }

    public static function get(int $change_id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $change_id), ARRAY_A);
        return $row ?: null;
    }

    public static function apply(int $change_id, ?int $user_id = null): bool
    {
        global $wpdb;
        $c = self::get($change_id);
        if (!$c || $c['status'] !== 'proposed') {
            return false;
        }

        // If someone edited the field since the proposal was made, don't overwrite their work.
        $current = SeoFields::get($c['object_type'], (int) $c['object_id'], $c['field']);
        if (trim($current) !== trim((string) $c['old_value'])) {
            $wpdb->update(self::table(), ['status' => 'stale'], ['id' => $change_id]);
            Log::info('changes', "Change #$change_id is stale (field edited since proposal); skipped.");
            return false;
        }

        if (!SeoFields::set($c['object_type'], (int) $c['object_id'], $c['field'], (string) $c['new_value'])) {
            $wpdb->update(self::table(), ['status' => 'failed'], ['id' => $change_id]);
            Log::error('changes', "Could not write change #$change_id.");
            return false;
        }

        $wpdb->update(self::table(), [
            'status'     => 'applied',
            'applied_at' => current_time('mysql', true),
            'decided_by' => $user_id,
            'baseline'   => wp_json_encode([
                'page' => Metrics::window((string) $c['url'], 28, 0),
                'site' => Metrics::window('', 28, 0),
            ]),
        ], ['id' => $change_id]);

        Log::info($c['agent'] ?: 'changes', sprintf('Applied %s on %s #%d (%s risk)%s', $c['field'], $c['object_type'], $c['object_id'], $c['risk'], $user_id ? ' – approved by user #' . $user_id : ''));
        do_action('seo_agent_change_applied', $c);
        return true;
    }

    public static function reject(int $change_id, int $user_id): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['status' => 'rejected', 'decided_by' => $user_id], ['id' => $change_id, 'status' => 'proposed']);
    }

    public static function revert(int $change_id, string $why = 'manual'): bool
    {
        global $wpdb;
        $c = self::get($change_id);
        if (!$c || $c['status'] !== 'applied') {
            return false;
        }
        if (!SeoFields::set($c['object_type'], (int) $c['object_id'], $c['field'], (string) $c['old_value'], true)) {
            return false;
        }
        $wpdb->update(self::table(), ['status' => 'reverted', 'reverted_at' => current_time('mysql', true)], ['id' => $change_id]);
        Log::info('changes', "Reverted change #$change_id ({$c['field']} on {$c['object_type']} #{$c['object_id']}): $why");
        do_action('seo_agent_change_applied', $c);
        return true;
    }

    /** Emergency: undo every change applied in the last N hours. */
    public static function revert_since(int $hours): int
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM ' . self::table() . " WHERE status='applied' AND applied_at >= %s ORDER BY id DESC",
            gmdate('Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS)
        ));
        $n = 0;
        foreach ($ids as $cid) {
            $n += self::revert((int) $cid, "bulk revert of last {$hours}h") ? 1 : 0;
        }
        return $n;
    }

    // ---- validation ---------------------------------------------------------

    private static function sanitize(string $field, string $v): ?string
    {
        $v = trim($v);
        return match ($field) {
            'seo_title', 'meta_description', 'focus_keyword', 'alt_text', 'post_title', 'excerpt'
                => trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($v))),
            'slug' => sanitize_title($v),
            'faq', 'related' => self::normalize_json($field, $v),
            default => $v,
        };
    }

    private static function normalize_json(string $field, string $v): ?string
    {
        $data = json_decode($v, true);
        if (!is_array($data)) {
            return null;
        }
        if ($field === 'related') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $data), static fn ($id) => get_post_status($id) === 'publish')));
            return wp_json_encode(array_slice($ids, 0, 6));
        }
        $faq = [];
        foreach ($data as $qa) {
            if (!empty($qa['question']) && !empty($qa['answer'])) {
                $faq[] = ['question' => wp_strip_all_tags($qa['question']), 'answer' => wp_kses_post($qa['answer'])];
            }
        }
        return $faq ? wp_json_encode(array_slice($faq, 0, 8), JSON_UNESCAPED_UNICODE) : null;
    }

    private static function validate(string $field, string $new, string $old): ?string
    {
        $len = mb_strlen($new);
        $banned = array_filter(array_map('trim', explode(',', (string) Settings::get('banned_phrases'))));
        foreach ($banned as $phrase) {
            if ($phrase !== '' && stripos(wp_strip_all_tags($new), $phrase) !== false && stripos($old, $phrase) === false) {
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
            case 'post_title':
                return ($len < 5 || $len > 120) ? "heading length $len outside 5–120" : null;
            case 'slug':
                return ($len < 3 || $len > 80) ? 'slug length out of range' : null;
            case 'content':
            case 'term_description':
                $old_words = Text::words($old);
                $new_words = Text::words($new);
                if ($old_words > 50 && $new_words < $old_words * 0.6) {
                    return "rewrite removes too much content ($old_words → $new_words words)";
                }
                // Links and images present before must survive the rewrite.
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
