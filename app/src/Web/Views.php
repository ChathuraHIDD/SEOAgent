<?php

namespace SEOAgentApp\Web;

use SEOAgentApp\App;
use SEOAgentApp\ChangeManager;
use SEOAgentApp\Db;
use SEOAgentApp\Issues;
use SEOAgentApp\Metrics;
use SEOAgentApp\Scheduler;
use SEOAgentApp\Site;

/**
 * Site dashboard tabs.
 */
final class Views
{
    private static function delta(int|float|null $now, int|float|null $before, bool $lowerBetter = false): string
    {
        if ($now === null || $before === null || (float) $before == 0.0) {
            return '';
        }
        $pct = ($now - $before) / abs($before) * 100;
        $good = $lowerBetter ? $pct < 0 : $pct > 0;
        return sprintf(' <small class="%s">%s%d%%</small>', $good ? 'up' : 'down', $pct > 0 ? '+' : '', round($pct));
    }

    public static function overview(Site $site, string $csrf): void
    {
        $sid = $site->id();
        $now = Metrics::window($sid, '', 28, 0);
        $prev = Metrics::window($sid, '', 28, 28);
        $ic = Issues::counts($sid);
        $pages = (int) Db::value('SELECT COUNT(*) FROM pages WHERE site_id=?', [$sid]);
        $crawled = (int) Db::value('SELECT COUNT(*) FROM pages WHERE site_id=? AND last_crawled IS NOT NULL', [$sid]);

        echo '<div class="tiles">';
        printf('<div class="tile">Clicks (28 days)<b>%s%s</b></div>', number_format($now['clicks']), self::delta($now['clicks'], $prev['clicks']));
        printf('<div class="tile">Impressions<b>%s%s</b></div>', number_format($now['impressions']), self::delta($now['impressions'], $prev['impressions']));
        printf('<div class="tile">Click-through rate<b>%s%%%s</b></div>', round($now['ctr'] * 100, 2), self::delta($now['ctr'], $prev['ctr']));
        printf('<div class="tile">Avg. Google position<b>%s%s</b></div>', $now['position'] ?? '–', self::delta($now['position'], $prev['position'], true));
        printf('<div class="tile">Pages audited<b>%d / %d</b></div>', $crawled, $pages);
        printf('<div class="tile">Open issues<b>%d</b><small>%d serious</small></div>', array_sum($ic), $ic['high']);
        printf('<div class="tile">Live improvements<b>%d</b><small>%d automatic today</small></div>',
            (int) Db::value("SELECT COUNT(*) FROM changes WHERE site_id=? AND status='applied'", [$sid]), ChangeManager::autoAppliedToday($site));
        echo '</div>';

        if (!$now['impressions'] && !$site->config('gsc_property')) {
            echo '<div class="notice">Connect Google Search Console (Settings + this site’s “Search Console property”) so the agent can see rankings, clicks and what people search for.</div>';
        }

        echo '<div class="cols"><div>';
        echo '<div class="card"><h2>Opportunities &amp; insights</h2>';
        $ins = Db::all("SELECT * FROM insights WHERE site_id=? AND status='open' ORDER BY priority, created_at DESC LIMIT 15", [$sid]);
        if (!$ins) {
            echo '<p class="muted">Insights appear after the weekly strategy and competitor runs.</p>';
        }
        foreach ($ins as $i) {
            echo '<div style="margin-bottom:14px"><b>P' . (int) $i['priority'] . ' · ' . View::h($i['title']) . '</b><div class="val">' . View::h($i['body']) . '</div>'
                . View::button($csrf, 'dismiss_insight', 'Dismiss', ['site' => $sid, 'id' => $i['id']], 'secondary small') . '</div>';
        }
        echo '</div><div class="card"><h2>What the agent has learned</h2><div class="val">'
            . View::h((string) (App::setting('playbook_' . $sid) ?: 'Lessons appear here once the agent has measured its changes (about 4 weeks).')) . '</div></div>';
        echo '</div><div>';

        $last = $site->lastRuns();
        echo '<div class="card"><h2>Agents</h2><table><tbody>';
        foreach (Scheduler::LABELS as $task => $label) {
            printf('<tr><td>%s</td><td class="muted small">%s</td><td>%s</td></tr>', $label,
                isset($last[$task]) ? View::ago(gmdate('Y-m-d H:i:s', (int) $last[$task])) : 'not yet',
                View::button($csrf, 'run', 'Run now', ['site' => $sid, 'task' => $task], 'secondary small'));
        }
        echo '</tbody></table><p>' . View::button($csrf, 'undo24', 'Emergency: undo the last 24 hours', ['site' => $sid], 'danger small', 'Undo every change applied to this site in the last 24 hours?') . '</p></div>';

        $test = $site->connector()->test();
        echo '<div class="card"><h2>Access</h2><p class="' . ($test['ok'] ? 'ok' : 'err') . '">' . View::h($test['message']) . '</p>';
        if ($test['capabilities']) {
            echo '<p class="small">Can work on: ' . View::h(implode(', ', $test['capabilities'])) . '</p>';
        }
        echo '</div></div></div>';
    }

    public static function review(Site $site, string $csrf): void
    {
        $sid = $site->id();
        $rows = Db::all("SELECT * FROM changes WHERE site_id=? AND status IN ('proposed','recommended')
            ORDER BY CASE status WHEN 'proposed' THEN 0 ELSE 1 END, CASE risk WHEN 'low' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END, id DESC LIMIT 300", [$sid]);
        if (!$rows) {
            echo '<div class="card"><p>Nothing to review right now. New suggestions appear here after each optimisation run.</p></div>';
            return;
        }
        echo '<p class="muted">“Apply” writes the change to your website immediately; you can undo it at any time under Changes. “Recommendation” means the agent cannot edit this on your site – copy the new text yourself, then click “Done”.</p>';
        echo '<form method="post" id="bulkform"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="bulk"><input type="hidden" name="site" value="' . $sid . '"><input type="hidden" name="tab" value="review">';
        echo '<p class="row"><button name="do" value="approve">Apply selected</button><button class="secondary" name="do" value="reject">Dismiss selected</button></p></form>';
        echo '<table><thead><tr><th></th><th>Page</th><th>What</th><th>Current → Suggested</th><th>Why</th><th></th></tr></thead><tbody>';
        foreach ($rows as $c) {
            $isRec = $c['status'] === 'recommended';
            printf('<tr><td>%s</td><td><a href="%s" target="_blank">%s</a></td><td>%s<br><small class="sev-%s">%s risk</small>%s</td><td style="width:42%%">%s</td><td class="small">%s</td><td>%s %s</td></tr>',
                $isRec ? '' : '<input type="checkbox" form="bulkform" name="ids[]" value="' . (int) $c['id'] . '">',
                View::h($c['url']), View::h(self::path($c['url'])), View::h(self::label($c['field'])),
                $c['risk'] === 'high' ? 'high' : ($c['risk'] === 'medium' ? 'medium' : 'low'), View::h($c['risk']),
                $isRec ? '<br><small class="muted">recommendation</small>' : '',
                self::diff($c), View::h($c['reason']),
                $isRec ? View::button($csrf, 'done', 'Done', ['site' => $sid, 'id' => $c['id'], 'tab' => 'review'], 'small')
                       : View::button($csrf, 'approve', 'Apply', ['site' => $sid, 'id' => $c['id'], 'tab' => 'review'], 'small'),
                View::button($csrf, 'reject', 'Dismiss', ['site' => $sid, 'id' => $c['id'], 'tab' => 'review'], 'secondary small'));
        }
        echo '</tbody></table>';
    }

    public static function changes(Site $site, string $csrf): void
    {
        $rows = Db::all("SELECT * FROM changes WHERE site_id=? AND status NOT IN ('proposed','recommended') ORDER BY id DESC LIMIT 300", [$site->id()]);
        if (!$rows) {
            echo '<div class="card"><p>No changes yet.</p></div>';
            return;
        }
        echo '<table><thead><tr><th>When</th><th>Page</th><th>What</th><th>Before → After</th><th>Status</th><th>Result</th><th></th></tr></thead><tbody>';
        foreach ($rows as $c) {
            $o = json_decode((string) $c['outcome'], true) ?: [];
            $result = isset($o['verdict']) ? View::h(str_replace('_', ' ', $o['verdict'])) . (isset($o['relative_change']) ? sprintf(' <small>(%+d%% clicks vs trend)</small>', round($o['relative_change'] * 100)) : '')
                : ($c['status'] === 'applied' ? '<small class="muted">measuring…</small>' : '');
            $status = View::h($c['status']) . ($c['status'] === 'applied' ? '<br><small class="muted">' . ($c['approved'] ? 'approved' : 'automatic') . '</small>' : '')
                . ($c['error'] ? '<br><small class="err">' . View::h($c['error']) . '</small>' : '');
            printf('<tr><td class="small">%s</td><td><a href="%s" target="_blank">%s</a></td><td>%s</td><td style="width:38%%">%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                View::ago($c['applied_at'] ?: $c['created_at']), View::h($c['url']), View::h(self::path($c['url'])), View::h(self::label($c['field'])),
                self::diff($c), $status, $result,
                $c['status'] === 'applied' ? View::button($csrf, 'undo', 'Undo', ['site' => $site->id(), 'id' => $c['id'], 'tab' => 'changes'], 'secondary small', 'Restore the original on the website?') : '');
        }
        echo '</tbody></table>';
    }

    public static function issues(Site $site): void
    {
        $rows = Db::all("SELECT * FROM issues WHERE site_id=? AND status='open' ORDER BY CASE severity WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END, type LIMIT 1000", [$site->id()]);
        if (!$rows) {
            echo '<div class="card"><p>No open issues' . (Db::value('SELECT 1 FROM pages WHERE site_id=? AND last_crawled IS NOT NULL LIMIT 1', [$site->id()]) ? '.' : ' yet – the first audit is still running.') . '</p></div>';
            return;
        }
        $byType = [];
        foreach ($rows as $r) {
            $byType[$r['type']][] = $r;
        }
        echo '<p class="muted">Content issues (titles, descriptions, alt text, thin pages) are fixed by the optimiser over time. Technical ones (speed, noindex, robots, broken links) usually need a setting change or a developer.</p>';
        foreach ($byType as $type => $items) {
            echo '<div class="card"><h2><span class="sev-' . View::h($items[0]['severity']) . '">' . View::h(ucfirst(str_replace('_', ' ', $type))) . '</span> <span class="muted small">' . count($items) . ' page(s)</span></h2><table><tbody>';
            foreach (array_slice($items, 0, 50) as $r) {
                printf('<tr><td style="width:40%%"><a href="%s" target="_blank">%s</a></td><td class="small">%s</td><td class="small muted">%s</td></tr>',
                    View::h($r['url']), View::h(self::path($r['url'])), View::h($r['details']), View::ago($r['first_seen']));
            }
            echo '</tbody></table>' . (count($items) > 50 ? '<p class="small muted">…and ' . (count($items) - 50) . ' more</p>' : '') . '</div>';
        }
    }

    public static function activity(Site $site): void
    {
        $rows = Db::all('SELECT * FROM log WHERE site_id=? ORDER BY id DESC LIMIT 200', [$site->id()]);
        echo '<table><tbody>';
        foreach ($rows as $l) {
            printf('<tr><td class="small muted" style="width:110px">%s</td><td class="small" style="width:110px">%s</td><td class="%s">%s</td></tr>',
                View::ago($l['created_at']), View::h($l['agent']), $l['level'] === 'error' ? 'err' : ($l['level'] === 'warn' ? 'sev-medium' : ''), View::h($l['message']));
        }
        echo '</tbody></table>';
        if (!$rows) {
            echo '<p class="muted">No activity yet.</p>';
        }
    }

    public static function siteSettings(Site $site, string $csrf): void
    {
        $c = $site->config();
        $sid = $site->id();
        $text = static fn (string $k, string $label, string $help = '', string $type = 'text') => printf(
            '<label>%s<input type="%s" name="%s" value="%s"><span class="help">%s</span></label>', $label, $type, $k, View::h((string) $c[$k]), $help);
        $area = static fn (string $k, string $label, string $help = '', int $rows = 3) => printf(
            '<label>%s<textarea name="%s" rows="%d">%s</textarea><span class="help">%s</span></label>', $label, $k, $rows, View::h((string) $c[$k]), $help);

        echo '<form method="post" class="card"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="save_site"><input type="hidden" name="site" value="' . $sid . '"><input type="hidden" name="tab" value="settings">';
        echo '<h2>Your brand</h2>';
        $text('brand_name', 'Brand name');
        $area('business_summary', 'What do you sell, and what makes you different?', 'Two or three sentences. The agent uses this in everything it writes.');
        $text('target_market', 'Who are your customers?', 'e.g. “Women 25–45 in Sri Lanka and the UK buying premium gifts”.');
        $area('brand_voice', 'Brand voice', 'How every piece of copy must sound.');
        $text('banned_phrases', 'Never use these phrases', 'Comma separated.');

        echo '<h2>How much freedom does the agent have?</h2>';
        printf('<label class="inline-check"><input type="checkbox" name="automatic" value="1"%s> <b>Automatic mode</b> – apply changes without asking, up to the level below</label><span class="help">When off (review mode), every change waits for you under “To review”.</span><br>',
            $c['dry_run'] ? '' : ' checked');
        echo '<label>Apply automatically up to<select name="auto_apply_tier">';
        foreach (['none' => 'Nothing – I approve everything', 'low' => 'Low risk: image alt text, meta descriptions', 'medium' => 'Medium: + SEO titles and product short descriptions', 'high' => 'Everything: + page text and headings (not recommended)'] as $k => $l) {
            printf('<option value="%s"%s>%s</option>', $k, $c['auto_apply_tier'] === $k ? ' selected' : '', $l);
        }
        echo '</select></label><div class="two">';
        $text('max_auto_changes_day', 'Max automatic changes per day', '', 'number');
        $text('page_cooldown_days', 'Days between changes to the same page', 'So each change can be measured.', 'number');
        echo '</div>';
        printf('<label class="inline-check"><input type="checkbox" name="auto_revert" value="1"%s> Automatically undo changes that reduce traffic</label><br><br>', $c['auto_revert'] ? ' checked' : '');
        $text('revert_threshold_pct', 'Undo threshold (% fewer clicks than expected)', '', 'number');
        $area('protected_urls', 'Never touch these pages', 'One URL per line (a URL also protects everything under it).');

        echo '<h2>Search data &amp; competitors</h2>';
        $text('gsc_property', 'Google Search Console property', 'Exactly as in Search Console: <code>sc-domain:example.com</code> or <code>https://www.example.com/</code>.');
        $area('competitors', 'Competitor websites', 'One domain per line.', 4);
        $area('seed_keywords', 'Most important keywords', 'One per line. The agent expands and prioritises these.', 4);
        echo '<div class="two">';
        $text('dataforseo_location', 'Rank-tracking country code', '2840 US · 2826 UK · 2144 Sri Lanka · 2036 Australia · 2124 Canada · 2356 India', 'number');
        $text('dataforseo_language', 'Rank-tracking language', 'en, si, ta, de, fr …');
        echo '</div>';
        $text('max_pages', 'Max pages to manage', '', 'number');
        echo '<button>Save</button></form>';

        $cr = $site->credentials();
        echo '<form method="post" class="card"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="update_access"><input type="hidden" name="site" value="' . $sid . '"><input type="hidden" name="tab" value="settings"><h2>Access</h2>';
        if ($site->platform() === 'wordpress') {
            printf('<label>WordPress username<input name="username" value="%s"></label><label>New application password<input type="password" name="app_password" placeholder="leave empty to keep"></label>', View::h($cr['username'] ?? ''));
        } elseif ($site->platform() === 'shopify') {
            printf('<label>Store address<input name="shop" value="%s"></label><label>New access token<input type="password" name="access_token" placeholder="leave empty to keep"></label>', View::h($cr['shop'] ?? ''));
        } else {
            echo '<p class="small">Read-only. To let the agent edit the site, remove it and add it again choosing WordPress or Shopify.</p>';
        }
        echo ($site->platform() !== 'generic' ? '<button>Update &amp; test access</button>' : '') . '</form>';

        echo '<form method="post" class="card"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="delete_site"><input type="hidden" name="site" value="' . $sid . '"><h2>Remove website</h2>
            <p class="small">Stops the agent and deletes its data for this site. Nothing on the website is changed. Type <b>' . View::h($site->domain()) . '</b> to confirm.</p>
            <input name="confirm" autocomplete="off"><br><button class="danger">Remove</button></form>';
    }

    private static function diff(array $c): string
    {
        $old = (string) $c['old_value'];
        $new = (string) $c['new_value'];
        if (in_array($c['field'], ['content', 'excerpt'], true)) {
            $old = \SEOAgentApp\Text::truncate(\SEOAgentApp\Text::plain($old), 1500);
            $new = \SEOAgentApp\Text::plain($new);
        }
        return '<div class="val old">' . View::h($old !== '' ? $old : '(empty / default)') . '</div><div class="val new">' . View::h($new) . '</div>';
    }

    private static function label(string $field): string
    {
        return [
            'seo_title' => 'SEO title', 'meta_description' => 'Meta description', 'title' => 'Heading / name',
            'content' => 'Page text', 'excerpt' => 'Short description', 'alt_text' => 'Image alt text',
        ][$field] ?? $field;
    }

    private static function path(string $url): string
    {
        $p = (string) parse_url($url, PHP_URL_PATH);
        return $p === '' || $p === '/' ? 'Home page' : urldecode(rtrim($p, '/'));
    }
}
