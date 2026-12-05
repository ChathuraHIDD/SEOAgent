<?php

namespace SEOAgent\Admin;

use SEOAgent\ChangeManager;
use SEOAgent\Insights;
use SEOAgent\Issues;
use SEOAgent\Llm;
use SEOAgent\Metrics;
use SEOAgent\Scheduler;
use SEOAgent\SeoFields;
use SEOAgent\Settings;
use SEOAgent\Sources;

/**
 * WP-Admin screens: Dashboard, Approvals, Change log, Issues, Settings.
 */
final class AdminUI
{
    private const CAP = 'manage_options';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        foreach (['approve', 'reject', 'revert', 'revert_24h', 'run_task', 'save_settings', 'dismiss_insight', 'bulk'] as $action) {
            add_action('admin_post_seo_agent_' . $action, [self::class, 'handle_' . $action]);
        }
    }

    public static function menu(): void
    {
        $pending = self::count_status('proposed');
        $badge = $pending ? sprintf(' <span class="awaiting-mod">%d</span>', $pending) : '';
        add_menu_page('SEO Agent', 'SEO Agent' . $badge, self::CAP, 'seo-agent', [self::class, 'page_dashboard'], 'dashicons-chart-line', 58);
        add_submenu_page('seo-agent', 'Dashboard', 'Dashboard', self::CAP, 'seo-agent', [self::class, 'page_dashboard']);
        add_submenu_page('seo-agent', 'Approvals', 'Approvals' . $badge, self::CAP, 'seo-agent-approvals', [self::class, 'page_approvals']);
        add_submenu_page('seo-agent', 'Change log', 'Change log', self::CAP, 'seo-agent-changes', [self::class, 'page_changes']);
        add_submenu_page('seo-agent', 'Issues', 'Issues', self::CAP, 'seo-agent-issues', [self::class, 'page_issues']);
        add_submenu_page('seo-agent', 'Settings', 'Settings', self::CAP, 'seo-agent-settings', [self::class, 'page_settings']);
    }

    private static function count_status(string $status): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}seo_agent_changes WHERE status=%s", $status));
    }

    // ---- shared helpers -------------------------------------------------------------

    private static function guard(string $action): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die('Not allowed.');
        }
        check_admin_referer('seo_agent_' . $action);
    }

    private static function action_url(string $action, array $args = []): string
    {
        return wp_nonce_url(add_query_arg(array_merge(['action' => 'seo_agent_' . $action], $args), admin_url('admin-post.php')), 'seo_agent_' . $action);
    }

    private static function back(string $page, string $notice): void
    {
        wp_safe_redirect(add_query_arg(['page' => $page, 'seo_agent_notice' => rawurlencode($notice)], admin_url('admin.php')));
        exit;
    }

    private static function header(string $title): void
    {
        echo '<div class="wrap seo-agent"><h1>' . esc_html($title) . '</h1>';
        if (!empty($_GET['seo_agent_notice'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(wp_unslash($_GET['seo_agent_notice'])) . '</p></div>';
        }
        $s = Settings::all();
        if (!$s['enabled']) {
            echo '<div class="notice notice-warning"><p><strong>The agent is switched off.</strong> Configure it under <a href="' . esc_url(admin_url('admin.php?page=seo-agent-settings')) . '">Settings</a> and enable it.</p></div>';
        } elseif ($s['dry_run']) {
            echo '<div class="notice notice-info"><p><strong>Dry-run mode:</strong> the agent proposes changes but does not apply any automatically. Review them under Approvals.</p></div>';
        }
        echo '<style>.seo-agent .tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:16px 0}
            .seo-agent .tile{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px}
            .seo-agent .tile b{display:block;font-size:24px;margin-top:4px}.seo-agent .up{color:#008a20}.seo-agent .down{color:#d63638}
            .seo-agent .cols{display:grid;grid-template-columns:1fr 1fr;gap:16px}@media(max-width:1100px){.seo-agent .cols{grid-template-columns:1fr}}
            .seo-agent .card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:4px 16px 16px;max-width:none}
            .seo-agent .val{white-space:pre-wrap;max-height:220px;overflow:auto;font-size:12px;background:#f6f7f7;padding:6px;border-radius:4px}
            .seo-agent .risk-low{color:#008a20}.seo-agent .risk-medium{color:#996800}.seo-agent .risk-high{color:#d63638}
            .seo-agent table.diff{font-size:12px}.seo-agent .ok{color:#008a20}.seo-agent .no{color:#a7aaad}</style>';
    }

    private static function delta(float|int|null $now, float|int|null $before, bool $lower_is_better = false): string
    {
        if ($now === null || $before === null || (float) $before == 0.0) {
            return '';
        }
        $pct = ($now - $before) / abs($before) * 100;
        $good = $lower_is_better ? $pct < 0 : $pct > 0;
        return sprintf(' <span class="%s">%s%d%%</span>', $good ? 'up' : 'down', $pct > 0 ? '+' : '', round($pct));
    }

    private static function object_label(array $c): string
    {
        $id = (int) $c['object_id'];
        if ($c['object_type'] === 'post') {
            return sprintf('<a href="%s">%s</a> <small>(%s)</small>', esc_url((string) get_edit_post_link($id)), esc_html(get_the_title($id) ?: "#$id"), esc_html((string) get_post_type($id)));
        }
        if ($c['object_type'] === 'term') {
            $t = get_term($id);
            return $t && !is_wp_error($t) ? sprintf('<a href="%s">%s</a> <small>(%s)</small>', esc_url((string) get_edit_term_link($t)), esc_html($t->name), esc_html($t->taxonomy)) : "term #$id";
        }
        return sprintf('Image #%d %s', $id, wp_get_attachment_image($id, [48, 48]));
    }

    // ---- Dashboard -------------------------------------------------------------------

    public static function page_dashboard(): void
    {
        self::header('SEO Agent');
        $now = Metrics::window('', 28, 0);
        $prev = Metrics::window('', 28, 28);
        $usage = (new Llm())->usage();
        $issue_counts = Issues::counts();

        echo '<div class="tiles">';
        printf('<div class="tile">Clicks (28d)<b>%s%s</b></div>', number_format_i18n($now['clicks']), self::delta($now['clicks'], $prev['clicks']));
        printf('<div class="tile">Impressions (28d)<b>%s%s</b></div>', number_format_i18n($now['impressions']), self::delta($now['impressions'], $prev['impressions']));
        printf('<div class="tile">CTR<b>%s%%%s</b></div>', round($now['ctr'] * 100, 2), self::delta($now['ctr'], $prev['ctr']));
        printf('<div class="tile">Avg. position<b>%s%s</b></div>', $now['position'] ?? '–', self::delta($now['position'], $prev['position'], true));
        printf('<div class="tile">Awaiting approval<b><a href="%s">%d</a></b></div>', esc_url(admin_url('admin.php?page=seo-agent-approvals')), self::count_status('proposed'));
        printf('<div class="tile">Open issues<b><a href="%s">%d</a></b><small>%d high</small></div>', esc_url(admin_url('admin.php?page=seo-agent-issues')),
            array_sum(array_map(static fn ($r) => (int) $r->n, $issue_counts)), (int) ($issue_counts['high']->n ?? 0));
        printf('<div class="tile">Changes live<b>%d</b><small>%d auto-applied today</small></div>', self::count_status('applied'), ChangeManager::auto_applied_today());
        printf('<div class="tile">AI spend this month<b>$%s</b><small>%d calls today</small></div>', number_format($usage['usd_month'], 2), $usage['calls_today']);
        echo '</div>';

        echo '<div class="cols"><div>';

        // Insights
        echo '<div class="card"><h2>Opportunities &amp; insights</h2>';
        $insights = Insights::open(15);
        if (!$insights) {
            echo '<p>No open insights yet. They appear after the weekly strategy and competitor runs.</p>';
        }
        foreach ($insights as $i) {
            printf('<p><strong>P%d · %s</strong> <small>(%s)</small><br>%s <a href="%s">dismiss</a></p>', (int) $i['priority'], esc_html($i['title']),
                esc_html($i['kind']), wp_kses_post(make_clickable(esc_html($i['body']))), esc_url(self::action_url('dismiss_insight', ['id' => $i['id']])));
        }
        echo '</div>';

        // Playbook
        echo '<div class="card"><h2>Learned playbook</h2><div class="val">' . esc_html(get_option('seo_agent_playbook', '') ?: 'The agent writes lessons here once it has measured the results of its changes (after about 4 weeks).') . '</div></div>';

        echo '</div><div>';

        // Agents
        $last = get_option('seo_agent_last_run', []);
        echo '<div class="card"><h2>Agents</h2><table class="widefat striped"><tbody>';
        foreach (Scheduler::TASKS as $task => $interval) {
            printf('<tr><td><strong>%s</strong></td><td>%s</td><td><a class="button button-small" href="%s">Run now</a></td></tr>', esc_html(ucfirst($task)),
                !empty($last[$task]) ? esc_html(human_time_diff((int) $last[$task]) . ' ago') : 'never',
                esc_url(self::action_url('run_task', ['task' => $task])));
        }
        echo '</tbody></table>';
        printf('<p><a class="button" href="%s" onclick="return confirm(\'Undo every change applied in the last 24 hours?\')">Emergency: undo last 24h</a></p>', esc_url(self::action_url('revert_24h')));
        echo '</div>';

        // Connections
        $c = [
            'Claude (Anthropic)'      => (new Llm())->available(),
            'Google Search Console'   => (new Sources\GoogleSearchConsole())->configured(),
            'Bing Webmaster'          => (new Sources\BingWebmaster())->configured(),
            'PageSpeed Insights key'  => Settings::get('pagespeed_api_key') !== '',
            'DataForSEO (SERPs)'      => (new Sources\DataForSeo())->configured(),
            'Competitors configured'  => (bool) Settings::competitor_domains(),
        ];
        echo '<div class="card"><h2>Connections</h2><ul>';
        foreach ($c as $label => $ok) {
            printf('<li><span class="%s">%s</span> %s</li>', $ok ? 'ok' : 'no', $ok ? '●' : '○', esc_html($label));
        }
        printf('<li>SEO plugin detected: <strong>%s</strong></li></ul></div>', esc_html(SeoFields::provider()));

        // Activity
        global $wpdb;
        $log = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}seo_agent_log ORDER BY id DESC LIMIT 25", ARRAY_A);
        echo '<div class="card"><h2>Recent activity</h2><table class="widefat striped"><tbody>';
        foreach ($log as $l) {
            printf('<tr><td><small>%s</small></td><td><small>%s</small></td><td class="%s">%s</td></tr>',
                esc_html(human_time_diff(strtotime($l['created_at'] . ' UTC')) . ' ago'), esc_html($l['agent']),
                $l['level'] === 'error' ? 'down' : '', esc_html($l['message']));
        }
        echo '</tbody></table></div>';

        echo '</div></div></div>';
    }

    // ---- Approvals -------------------------------------------------------------------

    public static function page_approvals(): void
    {
        global $wpdb;
        self::header('Approvals');
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}seo_agent_changes WHERE status='proposed' ORDER BY FIELD(risk,'low','medium','high'), id DESC LIMIT 200", ARRAY_A);
        if (!$rows) {
            echo '<p>Nothing is waiting for approval.</p></div>';
            return;
        }
        echo '<p>Higher-risk changes wait here for one-click approval. Approving applies the change immediately; it can be undone at any time from the Change log.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('seo_agent_bulk');
        echo '<input type="hidden" name="action" value="seo_agent_bulk">';
        echo '<p><button class="button button-primary" name="do" value="approve">Approve selected</button> <button class="button" name="do" value="reject">Reject selected</button></p>';
        echo '<table class="widefat striped"><thead><tr><td><input type="checkbox" onclick="document.querySelectorAll(\'.sa-cb\').forEach(c=>c.checked=this.checked)"></td><th>Page</th><th>Field</th><th>Current → Proposed</th><th>Why</th><th></th></tr></thead><tbody>';
        foreach ($rows as $c) {
            printf('<tr><td><input class="sa-cb" type="checkbox" name="ids[]" value="%d"></td><td>%s</td><td>%s<br><small class="risk-%s">%s risk</small></td><td style="width:45%%">%s</td><td><small>%s</small></td><td>'
                . '<a class="button button-primary button-small" href="%s">Approve</a> <a class="button button-small" href="%s">Reject</a></td></tr>',
                (int) $c['id'], self::object_label($c), esc_html($c['field']), esc_attr($c['risk']), esc_html($c['risk']), self::render_diff($c),
                esc_html($c['reason']), esc_url(self::action_url('approve', ['id' => $c['id']])), esc_url(self::action_url('reject', ['id' => $c['id']])));
        }
        echo '</tbody></table></form></div>';
    }

    private static function render_diff(array $c): string
    {
        if (in_array($c['field'], ['content', 'term_description'], true)) {
            $diff = wp_text_diff(wp_strip_all_tags((string) $c['old_value']), wp_strip_all_tags((string) $c['new_value']), ['show_split_view' => false]);
            return '<div class="val">' . ($diff ?: 'Markup-only change.') . '</div>';
        }
        return '<div class="val"><del>' . esc_html((string) $c['old_value'] ?: '(empty)') . '</del></div><div class="val"><ins>' . esc_html((string) $c['new_value']) . '</ins></div>';
    }

    // ---- Change log ------------------------------------------------------------------

    public static function page_changes(): void
    {
        global $wpdb;
        self::header('Change log');
        $status = isset($_GET['status']) ? sanitize_key($_GET['status']) : '';
        $where = $status ? $wpdb->prepare('WHERE status=%s', $status) : "WHERE status <> 'proposed'";
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}seo_agent_changes $where ORDER BY id DESC LIMIT 300", ARRAY_A);
        echo '<p>Every change the agent made, with its original value. ';
        foreach (['' => 'All', 'applied' => 'Live', 'reverted' => 'Reverted', 'rejected' => 'Rejected', 'stale' => 'Stale'] as $k => $label) {
            printf('<a href="%s">%s</a> · ', esc_url(admin_url('admin.php?page=seo-agent-changes' . ($k ? '&status=' . $k : ''))), esc_html($label));
        }
        echo '</p><table class="widefat striped"><thead><tr><th>When</th><th>Page</th><th>Field</th><th>Before → After</th><th>Status</th><th>Result</th><th></th></tr></thead><tbody>';
        foreach ($rows as $c) {
            $o = json_decode((string) $c['outcome'], true) ?: [];
            $result = isset($o['verdict']) ? esc_html($o['verdict']) . (isset($o['relative_change']) ? sprintf(' (%+d%% clicks vs trend)', round($o['relative_change'] * 100)) : '') : '<small>measuring…</small>';
            printf('<tr><td><small>%s</small></td><td>%s</td><td>%s<br><small>%s</small></td><td style="width:40%%">%s</td><td>%s%s</td><td>%s</td><td>%s</td></tr>',
                esc_html(get_date_from_gmt($c['applied_at'] ?: $c['created_at'], 'Y-m-d H:i')), self::object_label($c), esc_html($c['field']),
                esc_html($c['agent']), self::render_diff($c), esc_html($c['status']), $c['decided_by'] ? '<br><small>approved</small>' : ($c['status'] === 'applied' ? '<br><small>auto</small>' : ''),
                $c['status'] === 'applied' || $c['status'] === 'reverted' ? $result : '',
                $c['status'] === 'applied' ? sprintf('<a class="button button-small" href="%s">Undo</a>', esc_url(self::action_url('revert', ['id' => $c['id']]))) : '');
        }
        echo '</tbody></table></div>';
    }

    // ---- Issues ------------------------------------------------------------------------

    public static function page_issues(): void
    {
        global $wpdb;
        self::header('Issues');
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}seo_agent_issues WHERE status='open' ORDER BY FIELD(severity,'high','medium','low'), last_seen DESC LIMIT 500", ARRAY_A);
        echo '<p>Found by the technical auditor, monitor and performance agents. Many are fixed automatically by the optimizer; others (e.g. speed, noindex, site settings) need a developer or a setting change.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Severity</th><th>Issue</th><th>Where</th><th>Details</th><th>Since</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            printf('<tr><td class="risk-%s">%s</td><td>%s</td><td><a href="%s" target="_blank">%s</a></td><td><small>%s</small></td><td><small>%s</small></td></tr>',
                $r['severity'] === 'high' ? 'high' : ($r['severity'] === 'medium' ? 'medium' : 'low'), esc_html($r['severity']),
                esc_html(str_replace('_', ' ', $r['type'])), esc_url($r['url']), esc_html(wp_parse_url($r['url'], PHP_URL_PATH) ?: $r['url']),
                esc_html($r['details']), esc_html(human_time_diff(strtotime($r['first_seen'] . ' UTC')) . ' ago'));
        }
        echo '</tbody></table></div>';
    }

    // ---- Settings ------------------------------------------------------------------------

    public static function page_settings(): void
    {
        self::header('SEO Agent settings');
        $s = Settings::all();
        $text = static fn (string $k, string $label, string $help = '', string $type = 'text') => printf(
            '<tr><th><label for="%1$s">%2$s</label></th><td><input type="%5$s" class="regular-text" id="%1$s" name="s[%1$s]" value="%3$s" autocomplete="off"><p class="description">%4$s</p></td></tr>',
            esc_attr($k), esc_html($label), esc_attr((string) $s[$k]), wp_kses_post($help), esc_attr($type));
        $area = static fn (string $k, string $label, string $help = '', int $rows = 4) => printf(
            '<tr><th><label for="%1$s">%2$s</label></th><td><textarea class="large-text code" rows="%5$d" id="%1$s" name="s[%1$s]">%3$s</textarea><p class="description">%4$s</p></td></tr>',
            esc_attr($k), esc_html($label), esc_textarea((string) $s[$k]), wp_kses_post($help), $rows);
        $check = static fn (string $k, string $label, string $help = '') => printf(
            '<tr><th>%2$s</th><td><label><input type="checkbox" name="s[%1$s]" value="1" %3$s> %4$s</label></td></tr>',
            esc_attr($k), esc_html($label), checked(!empty($s[$k]), true, false), wp_kses_post($help));

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('seo_agent_save_settings');
        echo '<input type="hidden" name="action" value="seo_agent_save_settings">';

        echo '<h2>Autonomy &amp; safeguards</h2><table class="form-table">';
        $check('enabled', 'Agent enabled', 'Master switch. When off, nothing runs and nothing changes.');
        $check('dry_run', 'Dry-run', 'Propose changes only; never apply anything automatically.');
        echo '<tr><th>Apply automatically up to</th><td><select name="s[auto_apply_tier]">';
        foreach (['none' => 'Nothing – approve everything', 'low' => 'Low risk (alt text, meta descriptions, FAQs, related links)', 'medium' => 'Medium risk (+ SEO titles, product short descriptions, collection intros)', 'high' => 'Everything (+ page content, headings) – not recommended'] as $k => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($s['auto_apply_tier'], $k, false), esc_html($label));
        }
        echo '</select><p class="description">URL slugs and new pages always require approval. New pages are created as drafts.</p></td></tr>';
        $text('max_auto_changes_day', 'Max automatic changes per day', '', 'number');
        $text('page_cooldown_days', 'Cooldown per page (days)', 'Wait this long before changing the same field again, so results can be measured.', 'number');
        $text('protected_ids', 'Protected page IDs', 'Comma separated post/page/product IDs the agent must never touch.');
        $check('auto_revert', 'Auto-revert', 'Automatically undo changes that measurably reduce clicks and rankings.');
        $text('revert_threshold_pct', 'Revert threshold (%)', 'Relative click drop (vs. site trend) after 14 days that triggers a rollback.', 'number');
        echo '</table>';

        echo '<h2>Claude (AI)</h2><table class="form-table">';
        $text('anthropic_api_key', 'Anthropic API key', 'Create one at <a href="https://platform.claude.com/" target="_blank">platform.claude.com</a>. Stored in your database.', 'password');
        echo '<tr><th>Model</th><td><select name="s[model]">';
        foreach (['claude-opus-5-5' => 'Claude Opus 5.5 (recommended)', 'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (cheaper)', 'claude-fable-5-2' => 'Claude Fable 5.2 (most capable, expensive)'] as $k => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($s['model'], $k, false), esc_html($label));
        }
        echo '</select></td></tr>';
        $text('max_llm_calls_day', 'Max AI calls per day', '', 'number');
        $text('monthly_budget_usd', 'Monthly AI budget (USD)', 'The agent pauses AI work when this estimate is reached.', 'number');
        echo '</table>';

        echo '<h2>Brand</h2><table class="form-table">';
        $text('brand_name', 'Brand name');
        $area('business_summary', 'What the business sells', 'Two or three sentences. Used for context, schema and llms.txt.', 3);
        $text('target_market', 'Target market', 'e.g. "Affluent women 30–55 in the UK and EU, gifting and self-purchase".');
        $area('brand_voice', 'Brand voice & quality rules', 'How every piece of copy must sound.', 4);
        $text('banned_phrases', 'Banned phrases', 'Comma separated. Changes containing these are rejected.');
        echo '</table>';

        echo '<h2>Data sources</h2><table class="form-table">';
        $text('gsc_site_url', 'Search Console property', 'Exactly as in Search Console, e.g. <code>sc-domain:example.com</code> or <code>https://www.example.com/</code>.');
        $area('gsc_service_account', 'Search Console service account (JSON key)', 'Create a service account in Google Cloud, enable the Search Console API, download the JSON key, and add the service account e-mail as a <em>Full</em> user of the property.', 5);
        $text('bing_api_key', 'Bing Webmaster API key', 'Bing Webmaster Tools › Settings › API access.', 'password');
        $text('pagespeed_api_key', 'PageSpeed Insights API key', 'Optional, raises the rate limit.', 'password');
        $text('dataforseo_login', 'DataForSEO login', 'Optional. Enables live rank tracking, competitor SERPs and keyword volumes.');
        $text('dataforseo_password', 'DataForSEO password', '', 'password');
        $text('dataforseo_location', 'SERP location code', '2840 = United States, 2826 = United Kingdom, 2144 = Sri Lanka, 2036 = Australia, 2124 = Canada.', 'number');
        $text('dataforseo_language', 'SERP language code', 'e.g. en, de, fr, si, ta.');
        printf('<tr><th>IndexNow key</th><td><code>%s</code><p class="description">Served at %s – changed URLs are pushed to Bing/Yandex instantly.</p></td></tr>', esc_html($s['indexnow_key']), esc_html(home_url('/' . $s['indexnow_key'] . '.txt')));
        echo '</table>';

        echo '<h2>Competitors &amp; keywords</h2><table class="form-table">';
        $area('competitors', 'Competitor domains', 'One per line, e.g. competitor.com', 5);
        $area('seed_keywords', 'Seed keywords', 'One per line: your most important commercial keywords. The agent expands these.', 5);
        $text('max_competitor_pages', 'Competitor pages to crawl per week', '', 'number');
        echo '</table>';

        echo '<h2>AI search visibility</h2><table class="form-table">';
        $check('allow_ai_search_bots', 'AI search crawlers', 'Allow ChatGPT Search, Perplexity, Claude and similar to read and cite the site (recommended).');
        $check('allow_ai_training_bots', 'AI training crawlers', 'Allow GPTBot, ClaudeBot, Google-Extended, CCBot etc. to use content for model training. Does not affect search rankings.');
        $check('llms_txt', 'Publish /llms.txt', 'A curated map of key pages for AI assistants.');
        echo '</table>';

        echo '<h2>Scope</h2><table class="form-table">';
        $types = get_post_types(['public' => true], 'objects');
        echo '<tr><th>Content types</th><td>';
        foreach ($types as $t) {
            if ($t->name === 'attachment') {
                continue;
            }
            printf('<label style="margin-right:12px"><input type="checkbox" name="s[post_types][]" value="%s" %s> %s</label>', esc_attr($t->name), checked(in_array($t->name, (array) $s['post_types'], true), true, false), esc_html($t->label));
        }
        echo '</td></tr><tr><th>Collections / taxonomies</th><td>';
        foreach (get_taxonomies(['public' => true], 'objects') as $t) {
            printf('<label style="margin-right:12px"><input type="checkbox" name="s[taxonomies][]" value="%s" %s> %s</label>', esc_attr($t->name), checked(in_array($t->name, (array) $s['taxonomies'], true), true, false), esc_html($t->label));
        }
        echo '</td></tr></table>';

        submit_button('Save settings');
        echo '</form></div>';
    }

    // ---- handlers ------------------------------------------------------------------------

    public static function handle_save_settings(): void
    {
        self::guard('save_settings');
        $in = wp_unslash($_POST['s'] ?? []);
        $d = Settings::defaults();
        $out = [];
        foreach ($d as $k => $default) {
            if (is_bool($default)) {
                $out[$k] = !empty($in[$k]);
            } elseif (is_int($default)) {
                $out[$k] = isset($in[$k]) ? max(0, (int) $in[$k]) : Settings::get($k);
            } elseif (is_array($default)) {
                $out[$k] = array_map('sanitize_key', (array) ($in[$k] ?? []));
            } elseif (isset($in[$k])) {
                $multiline = in_array($k, ['gsc_service_account', 'brand_voice', 'business_summary', 'competitors', 'seed_keywords'], true);
                $out[$k] = $multiline ? sanitize_textarea_field($in[$k]) : sanitize_text_field($in[$k]);
            }
        }
        // The JSON key contains "\n" sequences that must survive verbatim.
        if (isset($in['gsc_service_account'])) {
            $raw = trim((string) $in['gsc_service_account']);
            $out['gsc_service_account'] = ($raw === '' || is_array(json_decode($raw, true))) ? $raw : Settings::get('gsc_service_account');
            delete_transient('seo_agent_gsc_token');
        }
        $out['auto_apply_tier'] = in_array($in['auto_apply_tier'] ?? '', ['none', 'low', 'medium', 'high'], true) ? $in['auto_apply_tier'] : 'low';
        unset($out['indexnow_key']);
        Settings::update($out);
        self::back('seo-agent-settings', 'Settings saved.');
    }

    public static function handle_approve(): void
    {
        self::guard('approve');
        $ok = ChangeManager::apply((int) ($_GET['id'] ?? 0), get_current_user_id());
        self::back('seo-agent-approvals', $ok ? 'Change applied.' : 'Change could not be applied (the field was edited since it was proposed).');
    }

    public static function handle_reject(): void
    {
        self::guard('reject');
        ChangeManager::reject((int) ($_GET['id'] ?? 0), get_current_user_id());
        self::back('seo-agent-approvals', 'Change rejected.');
    }

    public static function handle_bulk(): void
    {
        self::guard('bulk');
        $ids = array_map('intval', (array) ($_POST['ids'] ?? []));
        $do = ($_POST['do'] ?? '') === 'approve' ? 'approve' : 'reject';
        $n = 0;
        foreach ($ids as $id) {
            if ($do === 'approve') {
                $n += ChangeManager::apply($id, get_current_user_id()) ? 1 : 0;
            } else {
                ChangeManager::reject($id, get_current_user_id());
                $n++;
            }
        }
        self::back('seo-agent-approvals', sprintf('%d change(s) %s.', $n, $do === 'approve' ? 'applied' : 'rejected'));
    }

    public static function handle_revert(): void
    {
        self::guard('revert');
        $ok = ChangeManager::revert((int) ($_GET['id'] ?? 0), 'undone by user #' . get_current_user_id());
        self::back('seo-agent-changes', $ok ? 'Change undone – original value restored.' : 'Could not undo this change.');
    }

    public static function handle_revert_24h(): void
    {
        self::guard('revert_24h');
        $n = ChangeManager::revert_since(24);
        self::back('seo-agent', "$n change(s) from the last 24 hours were undone.");
    }

    public static function handle_run_task(): void
    {
        self::guard('run_task');
        $task = sanitize_key($_GET['task'] ?? '');
        if (isset(Scheduler::TASKS[$task])) {
            wp_schedule_single_event(time(), 'seo_agent_run_task', [$task]);
            spawn_cron();
        }
        self::back('seo-agent', "\"$task\" started in the background. Check Recent activity in a minute.");
    }

    public static function handle_dismiss_insight(): void
    {
        self::guard('dismiss_insight');
        Insights::dismiss((int) ($_GET['id'] ?? 0));
        self::back('seo-agent', 'Insight dismissed.');
    }
}
