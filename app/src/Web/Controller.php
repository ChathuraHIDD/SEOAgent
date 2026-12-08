<?php

namespace SEOAgentApp\Web;

use SEOAgentApp\App;
use SEOAgentApp\ChangeManager;
use SEOAgentApp\Connectors\Detector;
use SEOAgentApp\Connectors\Factory;
use SEOAgentApp\Crypto;
use SEOAgentApp\Db;
use SEOAgentApp\Issues;
use SEOAgentApp\Llm;
use SEOAgentApp\Metrics;
use SEOAgentApp\Scheduler;
use SEOAgentApp\Site;
use SEOAgentApp\Sources\SearchConsole;

/**
 * The web dashboard. Plain PHP, no framework.
 */
final class Controller
{
    public function handle(): void
    {
        session_name('seoagent');
        session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
        $r = $_GET['r'] ?? '';

        if (!App::setting('admin_password_hash')) {
            $this->setup();
            return;
        }
        if (empty($_SESSION['auth'])) {
            $this->login();
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
                http_response_code(400);
                exit('Session expired – go back and try again.');
            }
            $this->post((string) ($_POST['action'] ?? ''));
            return;
        }
        match ($r) {
            'add'      => $this->pageAdd(),
            'site'     => $this->pageSite(),
            'settings' => $this->pageSettings(),
            'logout'   => $this->logout(),
            default    => $this->pageHome(),
        };
    }

    // ---- auth -------------------------------------------------------------------------

    private function setup(): void
    {
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $p = (string) ($_POST['password'] ?? '');
            if (mb_strlen($p) < 8) {
                $err = 'Use at least 8 characters.';
            } elseif ($p !== ($_POST['password2'] ?? '')) {
                $err = 'The passwords do not match.';
            } else {
                App::setSetting('admin_password_hash', password_hash($p, PASSWORD_DEFAULT));
                $_SESSION['auth'] = true;
                $this->redirect('?r=settings&welcome=1');
            }
        }
        View::page('Welcome', function () use ($err) {
            echo '<div class="card narrow"><h1>Welcome to SEO Agent</h1><p>Create a password to protect this dashboard. It stores access to your websites.</p>';
            if ($err) {
                echo '<p class="err">' . View::h($err) . '</p>';
            }
            echo '<form method="post"><label>Password<input type="password" name="password" required autofocus></label>
                  <label>Repeat password<input type="password" name="password2" required></label><button>Create password</button></form></div>';
        }, false);
    }

    private function login(): void
    {
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            usleep(400000);
            if (password_verify((string) ($_POST['password'] ?? ''), (string) App::setting('admin_password_hash'))) {
                session_regenerate_id(true);
                $_SESSION['auth'] = true;
                $this->redirect('?');
            }
            $err = 'Wrong password.';
        }
        View::page('Sign in', function () use ($err) {
            echo '<div class="card narrow"><h1>SEO Agent</h1>' . ($err ? '<p class="err">' . View::h($err) . '</p>' : '')
                . '<form method="post"><label>Password<input type="password" name="password" required autofocus></label><button>Sign in</button></form></div>';
        }, false);
    }

    private function logout(): void
    {
        $_SESSION = [];
        session_destroy();
        $this->redirect('?');
    }

    private function redirect(string $to): never
    {
        header('Location: ' . $to);
        exit;
    }

    private function flash(string $msg): void
    {
        $_SESSION['flash'] = $msg;
    }

    // ---- pages --------------------------------------------------------------------------

    private function pageHome(): void
    {
        $sites = Site::all();
        $u = Llm::usage();
        View::page('Websites', function () use ($sites, $u) {
            if (!App::setting('anthropic_api_key')) {
                echo '<div class="notice">Add your Anthropic API key in <a href="?r=settings">Settings</a> so the agent can write improvements.</div>';
            }
            echo '<div class="row between"><h1>Your websites</h1><a class="btn" href="?r=add">+ Add website</a></div>';
            if (!$sites) {
                echo '<div class="card"><h2>Start with a website</h2><p>Enter a domain, give the agent access, and press Start. It audits the site, fixes what it can, and keeps improving it around the clock.</p><a class="btn" href="?r=add">Add your first website</a></div>';
            }
            echo '<div class="grid">';
            foreach ($sites as $s) {
                $sid = $s->id();
                $now = Metrics::window($sid, '', 28, 0);
                $ic = Issues::counts($sid);
                $pending = (int) Db::value("SELECT COUNT(*) FROM changes WHERE site_id=? AND status IN ('proposed','recommended')", [$sid]);
                $applied = (int) Db::value("SELECT COUNT(*) FROM changes WHERE site_id=? AND status='applied'", [$sid]);
                printf('<a class="card site" href="?r=site&id=%d"><div class="row between"><h2>%s</h2><span class="pill %s">%s</span></div>
                    <p class="muted">%s%s</p><div class="stats"><span><b>%s</b> clicks (28d)</span><span><b>%d</b> live changes</span><span><b>%d</b> to review</span><span><b>%d</b> issues</span></div></a>',
                    $sid, View::h($s->domain()), $s->running() ? 'on' : 'off', $s->running() ? ($s->config('dry_run') ? 'Running · review mode' : 'Running') : 'Paused',
                    View::h(ucfirst($s->platform())), $s->platform() === 'generic' ? ' · read-only' : '',
                    number_format($now['clicks']), $applied, $pending, array_sum($ic));
            }
            echo '</div>';
            printf('<p class="muted small">AI usage: %d calls today · $%.2f this month (budget $%s)</p>', $u['calls_today'], $u['usd_month'], View::h((string) App::setting('monthly_budget_usd')));
        });
    }

    private function pageAdd(): void
    {
        $domain = trim((string) ($_GET['domain'] ?? ''));
        $det = $domain !== '' ? Detector::detect($domain) : null;
        View::page('Add website', function () use ($domain, $det) {
            echo '<h1>Add a website</h1>';
            echo '<form class="card" method="get"><input type="hidden" name="r" value="add"><label>Website domain
                <input name="domain" placeholder="mystore.com" value="' . View::h($domain) . '" required autofocus></label><button>Check website</button></form>';
            if (!$det) {
                return;
            }
            if (!$det['ok']) {
                echo '<p class="err">' . View::h($det['message']) . '</p>';
                return;
            }
            $platform = $_GET['platform'] ?? $det['platform'];
            echo '<div class="card"><h2>' . View::h(parse_url($det['base_url'], PHP_URL_HOST)) . '</h2><p class="ok">' . View::h($det['message']) . '</p>';
            echo '<p class="small">Wrong platform? <a href="?r=add&domain=' . urlencode($domain) . '&platform=wordpress">WordPress</a> · <a href="?r=add&domain=' . urlencode($domain) . '&platform=shopify">Shopify</a> · <a href="?r=add&domain=' . urlencode($domain) . '&platform=generic">Other / read-only</a></p>';
            echo '<form method="post"><input type="hidden" name="csrf" value="' . View::h($_SESSION['csrf']) . '"><input type="hidden" name="action" value="connect">
                  <input type="hidden" name="base_url" value="' . View::h($det['base_url']) . '"><input type="hidden" name="platform" value="' . View::h($platform) . '">';
            if ($platform === 'wordpress') {
                echo '<h3>Give access (WordPress)</h3><ol class="small"><li>In WordPress go to <b>Users › Profile</b>.</li><li>Scroll to <b>Application Passwords</b>, type the name “SEO Agent”, click <b>Add New Application Password</b>.</li><li>Copy the password it shows and paste it below. You can revoke it at any time from the same screen.</li></ol>
                      <label>WordPress username<input name="username" required autocomplete="off"></label>
                      <label>Application password<input name="app_password" required autocomplete="off" placeholder="xxxx xxxx xxxx xxxx xxxx xxxx"></label>
                      <p class="small muted">Tip: install the free Rank Math plugin to let the agent also edit SEO titles and meta descriptions. Without it, those come as ready-to-paste recommendations.</p>';
            } elseif ($platform === 'shopify') {
                echo '<h3>Give access (Shopify)</h3><ol class="small"><li>In Shopify Admin go to <b>Settings › Apps and sales channels › Develop apps</b> (allow custom app development if asked).</li>
                      <li><b>Create an app</b> named “SEO Agent” › <b>Configure Admin API scopes</b>: tick <code>read_products</code>, <code>write_products</code>, <code>read_content</code>, <code>write_content</code>, <code>read_files</code>, <code>write_files</code>.</li>
                      <li><b>Install app</b>, then reveal and copy the <b>Admin API access token</b> (starts with <code>shpat_</code>).</li></ol>
                      <label>Store address<input name="shop" required value="' . View::h($det['shop'] ?? '') . '" placeholder="yourstore.myshopify.com"></label>
                      <label>Admin API access token<input name="access_token" required autocomplete="off" placeholder="shpat_…"></label>';
            } else {
                echo '<h3>Read-only mode</h3><p class="small">No access needed. The agent audits the site, tracks rankings and competitors, and writes ready-to-paste fixes for you or your developer. You can add access later.</p>';
            }
            echo '<label>Google Search Console property <span class="muted">(optional, recommended)</span><input name="gsc_property" placeholder="sc-domain:' . View::h(preg_replace('#^www\.#', '', (string) parse_url($det['base_url'], PHP_URL_HOST))) . '"></label>
                  <button class="big">Connect &amp; start</button><p class="small muted">The agent starts in <b>review mode</b>: it audits and proposes improvements, and you approve them. Switch on automatic mode in the site’s settings when you are happy.</p></form></div>';
        });
    }

    private function pageSite(): void
    {
        $site = Site::find((int) ($_GET['id'] ?? 0)) ?? $this->redirect('?');
        $tab = $_GET['tab'] ?? 'overview';
        View::page($site->domain(), function () use ($site, $tab) {
            $sid = $site->id();
            $csrf = View::h($_SESSION['csrf']);
            $btn = static fn (string $action, string $label, array $extra = [], string $class = '') => View::button($csrf, $action, $label, ['site' => $sid] + $extra, $class);

            echo '<div class="row between"><div><a class="muted small" href="?">← All websites</a><h1>' . View::h($site->domain()) . '</h1><p class="muted">'
                . View::h(ucfirst($site->platform())) . ' · <a href="' . View::h($site->baseUrl()) . '" target="_blank">' . View::h($site->baseUrl()) . '</a></p></div><div class="row">';
            echo $site->running()
                ? '<span class="pill on">' . ($site->config('dry_run') ? 'Running · review mode' : 'Running · automatic') . '</span>' . $btn('pause', 'Pause')
                : '<span class="pill off">Paused</span>' . $btn('start', 'Start', [], 'big');
            echo '</div></div>';

            $tabs = ['overview' => 'Overview', 'review' => 'To review', 'changes' => 'Changes', 'issues' => 'Issues', 'activity' => 'Activity', 'settings' => 'Site settings'];
            $pending = (int) Db::value("SELECT COUNT(*) FROM changes WHERE site_id=? AND status IN ('proposed','recommended')", [$sid]);
            echo '<nav class="tabs">';
            foreach ($tabs as $k => $label) {
                printf('<a class="%s" href="?r=site&id=%d&tab=%s">%s%s</a>', $tab === $k ? 'active' : '', $sid, $k, $label, $k === 'review' && $pending ? " <span class=\"badge\">$pending</span>" : '');
            }
            echo '</nav>';

            match ($tab) {
                'review'   => Views::review($site, $csrf),
                'changes'  => Views::changes($site, $csrf),
                'issues'   => Views::issues($site),
                'activity' => Views::activity($site),
                'settings' => Views::siteSettings($site, $csrf),
                default    => Views::overview($site, $csrf),
            };
        });
    }

    private function pageSettings(): void
    {
        View::page('Settings', function () {
            $csrf = View::h($_SESSION['csrf']);
            if (!empty($_GET['welcome'])) {
                echo '<div class="notice">Step 1: paste your Anthropic API key below. Step 2: add your website.</div>';
            }
            echo '<h1>Settings</h1><form class="card" method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="save_settings">';
            echo '<h2>AI (Claude)</h2>';
            View::secret('anthropic_api_key', 'Anthropic API key', 'Create one at <a href="https://platform.claude.com" target="_blank">platform.claude.com</a> › API keys.');
            echo '<label>Model<select name="model">';
            foreach (['claude-opus-5-5' => 'Claude Opus 5.5 – recommended', 'claude-sonnet-5-5' => 'Claude Sonnet 5.5 – about half the cost', 'claude-fable-5-2' => 'Claude Fable 5.2 – most capable, most expensive'] as $k => $l) {
                printf('<option value="%s"%s>%s</option>', $k, App::setting('model') === $k ? ' selected' : '', $l);
            }
            echo '</select></label>';
            printf('<div class="two"><label>Max AI calls per day<input type="number" name="max_llm_calls_day" value="%d"></label><label>Monthly AI budget (USD)<input type="number" name="monthly_budget_usd" value="%d"></label></div>',
                (int) App::setting('max_llm_calls_day'), (int) App::setting('monthly_budget_usd'));
            echo '<h2>Search data (shared by all websites)</h2>';
            View::secret('gsc_service_account', 'Google service account (JSON key)', 'Google Cloud › create a service account › enable “Google Search Console API” › Keys › Add key › JSON. Then in Search Console › Settings › Users, add the service account e-mail as a <b>Full</b> user on each website.', true);
            if (SearchConsole::credentials()) {
                try {
                    $props = SearchConsole::properties();
                    echo '<p class="small ok">Google connected. Properties visible: ' . View::h($props ? implode(', ', $props) : 'none yet – add the service account e-mail to your Search Console properties') . '</p>';
                } catch (\Throwable $e) {
                    echo '<p class="small err">' . View::h($e->getMessage()) . '</p>';
                }
            }
            View::secret('bing_api_key', 'Bing Webmaster API key', 'Bing Webmaster Tools › Settings › API access.');
            View::secret('pagespeed_api_key', 'PageSpeed Insights API key (optional)', 'Raises Google’s speed-test limits.');
            echo '<h2>Rank tracking (optional)</h2>';
            printf('<label>DataForSEO login<input name="dataforseo_login" value="%s" autocomplete="off"></label>', View::h((string) App::setting('dataforseo_login')));
            View::secret('dataforseo_password', 'DataForSEO password', 'Enables live Google rank tracking for you and your competitors, and keyword volumes.');
            echo '<button>Save settings</button></form>';
            echo '<form class="card" method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="change_password"><h2>Dashboard password</h2>
                  <label>New password<input type="password" name="password" minlength="8" required></label><button>Change password</button></form>';
        });
    }

    // ---- actions ------------------------------------------------------------------------

    private function post(string $action): void
    {
        $site = isset($_POST['site']) ? Site::find((int) $_POST['site']) : null;
        $back = $site ? '?r=site&id=' . $site->id() . (isset($_POST['tab']) ? '&tab=' . urlencode((string) $_POST['tab']) : '') : '?';
        $id = (int) ($_POST['id'] ?? 0);

        switch ($action) {
            case 'connect':
                $this->connect();
                return;
            case 'save_settings':
                foreach (['anthropic_api_key', 'gsc_service_account', 'bing_api_key', 'pagespeed_api_key', 'dataforseo_password'] as $k) {
                    if (isset($_POST[$k]) && trim((string) $_POST[$k]) !== '' && !str_starts_with((string) $_POST[$k], '••')) {
                        $v = trim((string) $_POST[$k]);
                        if ($k === 'gsc_service_account' && !is_array(json_decode($v, true))) {
                            $this->flash('The Google key must be the full JSON file contents.');
                            $this->redirect('?r=settings');
                        }
                        App::setSetting($k, $v);
                    }
                    if (!empty($_POST['clear_' . $k])) {
                        App::setSetting($k, '');
                    }
                }
                App::setSetting('model', in_array($_POST['model'] ?? '', ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-2'], true) ? $_POST['model'] : 'claude-opus-5-5');
                App::setSetting('max_llm_calls_day', max(1, (int) $_POST['max_llm_calls_day']));
                App::setSetting('monthly_budget_usd', max(1, (int) $_POST['monthly_budget_usd']));
                App::setSetting('dataforseo_login', trim((string) ($_POST['dataforseo_login'] ?? '')));
                $this->flash('Settings saved.');
                $this->redirect(Site::all() ? '?r=settings' : '?r=add');
            case 'change_password':
                if (mb_strlen((string) $_POST['password']) >= 8) {
                    App::setSetting('admin_password_hash', password_hash((string) $_POST['password'], PASSWORD_DEFAULT));
                    $this->flash('Password changed.');
                }
                $this->redirect('?r=settings');
        }

        if (!$site) {
            $this->redirect('?');
        }
        switch ($action) {
            case 'start':
                Db::update('sites', ['status' => 'running'], ['id' => $site->id()]);
                Scheduler::spawn($site->id());
                $this->flash('Started. The first audit is running now – results appear here within a few minutes.');
                break;
            case 'pause':
                Db::update('sites', ['status' => 'paused'], ['id' => $site->id()]);
                $this->flash('Paused. Nothing will change on the site until you press Start.');
                break;
            case 'run':
                $task = (string) ($_POST['task'] ?? '');
                if (isset(Scheduler::TASKS[$task])) {
                    $php = PHP_BINARY ?: 'php';
                    exec(sprintf('%s %s run %d %s > /dev/null 2>&1 &', escapeshellarg($php), escapeshellarg(App::root() . '/bin/agent'), $site->id(), escapeshellarg($task)));
                    $this->flash(Scheduler::LABELS[$task] . ' started in the background.');
                }
                break;
            case 'approve':
                $this->flash(ChangeManager::apply($site, $id, true) ? 'Applied to the website.' : 'Could not apply – see the Changes tab for the reason.');
                break;
            case 'reject':
                ChangeManager::reject($site, $id);
                $this->flash('Dismissed.');
                break;
            case 'done':
                ChangeManager::markDone($site, $id);
                $this->flash('Marked as done. The agent will measure its effect.');
                break;
            case 'undo':
                $this->flash(ChangeManager::revert($site, $id, 'undone from dashboard') ? 'Undone – the original is back on the site.' : 'Could not undo this change.');
                break;
            case 'undo24':
                $this->flash(ChangeManager::revertSince($site, 24) . ' change(s) from the last 24 hours were undone.');
                break;
            case 'bulk':
                $n = 0;
                foreach ((array) ($_POST['ids'] ?? []) as $cid) {
                    if (($_POST['do'] ?? '') === 'approve') {
                        $n += ChangeManager::apply($site, (int) $cid, true) ? 1 : 0;
                    } else {
                        ChangeManager::reject($site, (int) $cid);
                        $n++;
                    }
                }
                $this->flash("$n change(s) " . (($_POST['do'] ?? '') === 'approve' ? 'applied.' : 'dismissed.'));
                break;
            case 'dismiss_insight':
                Db::exec("UPDATE insights SET status='dismissed' WHERE id=? AND site_id=?", [$id, $site->id()]);
                break;
            case 'save_site':
                $this->saveSite($site);
                break;
            case 'update_access':
                $creds = array_filter(array_map('trim', array_intersect_key($_POST, array_flip(['username', 'app_password', 'shop', 'access_token']))));
                if ($creds) {
                    $site->setCredentials(array_merge($site->credentials(), $creds));
                    $test = $site->connector()->test();
                    $this->flash(($test['ok'] ? '✓ ' : '✗ ') . $test['message']);
                }
                break;
            case 'delete_site':
                if (($_POST['confirm'] ?? '') === $site->domain()) {
                    Db::exec('DELETE FROM sites WHERE id=?', [$site->id()]);
                    foreach (['page_metrics', 'queries', 'rankings', 'competitor_pages'] as $t) {
                        Db::exec("DELETE FROM $t WHERE site_id=?", [$site->id()]);
                    }
                    $this->flash('Website removed from the agent. Nothing on the website itself was changed.');
                    $this->redirect('?');
                }
                $this->flash('Type the domain exactly to confirm removal.');
                break;
        }
        $this->redirect($back);
    }

    private function connect(): void
    {
        $base = rtrim((string) ($_POST['base_url'] ?? ''), '/');
        $platform = in_array($_POST['platform'] ?? '', ['wordpress', 'shopify', 'generic'], true) ? $_POST['platform'] : 'generic';
        $domain = preg_replace('#^www\.#', '', strtolower((string) parse_url($base, PHP_URL_HOST)));
        if ($domain === '') {
            $this->redirect('?r=add');
        }
        $creds = match ($platform) {
            'wordpress' => ['username' => trim((string) $_POST['username']), 'app_password' => trim((string) $_POST['app_password'])],
            'shopify'   => ['shop' => strtolower(trim((string) $_POST['shop'])), 'access_token' => trim((string) $_POST['access_token'])],
            default     => [],
        };

        $existing = Db::one('SELECT id FROM sites WHERE domain=?', [$domain]);
        $tmp = new Site(['id' => 0, 'domain' => $domain, 'base_url' => $base, 'platform' => $platform, 'credentials' => Crypto::encrypt(json_encode($creds)), 'config' => '{}', 'status' => 'paused', 'last_runs' => '{}']);
        $test = Factory::for($tmp)->test();
        if (!$test['ok']) {
            View::page('Connection failed', function () use ($test, $domain) {
                echo '<div class="card"><h1>Could not connect</h1><p class="err">' . View::h($test['message']) . '</p><a class="btn" href="?r=add&domain=' . urlencode($domain) . '">Try again</a></div>';
            });
            return;
        }
        $config = array_merge(Site::configDefaults(), ['brand_name' => $domain, 'gsc_property' => trim((string) ($_POST['gsc_property'] ?? ''))]);
        if ($existing) {
            $id = (int) $existing['id'];
            Db::update('sites', ['base_url' => $base, 'platform' => $platform, 'credentials' => $tmp->row['credentials'], 'status' => 'running'], ['id' => $id]);
        } else {
            $id = Db::insert('sites', ['domain' => $domain, 'base_url' => $base, 'platform' => $platform, 'credentials' => $tmp->row['credentials'],
                'config' => json_encode($config), 'status' => 'running', 'created_at' => Db::now(), 'last_runs' => '{}']);
        }
        Scheduler::spawn($id);
        $this->flash('✓ ' . $test['message'] . ' Can work on: ' . implode(', ', $test['capabilities']) . '. The first audit is running now – tell the agent about your brand under Site settings.');
        $this->redirect('?r=site&id=' . $id . '&tab=settings');
    }

    private function saveSite(Site $site): void
    {
        $in = $_POST;
        $d = Site::configDefaults();
        $out = [];
        foreach ($d as $k => $default) {
            if (is_bool($default)) {
                $out[$k] = !empty($in[$k]);
            } elseif (is_int($default)) {
                $out[$k] = isset($in[$k]) ? max(0, (int) $in[$k]) : $site->config($k);
            } elseif (isset($in[$k])) {
                $out[$k] = trim(str_replace("\0", '', (string) $in[$k]));
            }
        }
        if (isset($in['auto_apply_tier'])) {
            $out['auto_apply_tier'] = in_array($in['auto_apply_tier'], ['none', 'low', 'medium', 'high'], true) ? $in['auto_apply_tier'] : 'low';
        }
        $out['dry_run'] = empty($in['automatic']);
        $site->setConfig($out);
        $this->flash('Site settings saved.');
    }
}
