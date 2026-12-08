<?php
/**
 * Offline tests for the standalone app (no network, no API cost).
 *   php tests/app-smoke.php
 */

$app = dirname(__DIR__) . '/app';
$data = sys_get_temp_dir() . '/seo-agent-test-' . bin2hex(random_bytes(4));
mkdir($data, 0700, true);
putenv("SEO_AGENT_DATA=$data");
$_ENV['SEO_AGENT_DATA'] = $data;
require $app . '/vendor/autoload.php';

use SEOAgentApp\App;
use SEOAgentApp\ChangeManager;
use SEOAgentApp\Connectors\Connector;
use SEOAgentApp\Connectors\Factory;
use SEOAgentApp\Crawler;
use SEOAgentApp\Crypto;
use SEOAgentApp\Db;
use SEOAgentApp\Site;
use SEOAgentApp\Text;
use SEOAgentApp\Web\Views;

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    $fail += $ok ? 0 : 1;
}

/** In-memory website. */
final class FakeConnector implements Connector
{
    public array $pages = ['10' => ['url' => 'https://shop.test/rings/', 'title' => 'Rings', 'seo_title' => 'Rings – Shop', 'meta_description' => '', 'content' => '<p>Rings.</p>']];
    public function platform(): string { return 'fake'; }
    public function test(): array { return ['ok' => true, 'message' => 'ok', 'capabilities' => ['pages']]; }
    public function canWrite(): bool { return true; }
    public function inventory(int $limit): array { return [['ref_type' => 'page', 'ref_id' => '10', 'url' => $this->pages['10']['url'], 'title' => 'Rings']]; }
    public function fields(string $refType): array { return ['seo_title', 'meta_description', 'content']; }
    public function writable(string $refType, string $field): bool { return $field !== 'content'; }
    public function read(string $refType, string $refId): ?array { return $this->pages[$refId] ?? null; }
    public function write(string $refType, string $refId, string $field, string $value): bool|string { $this->pages[$refId][$field] = $value; return true; }
    public function createDraft(string $title, string $html, string $seoTitle, string $metaDescription): ?string { return null; }
}

try {
    // Settings & encryption
    App::setSetting('anthropic_api_key', 'sk-ant-test-123');
    $raw = (string) Db::value("SELECT value FROM settings WHERE key='anthropic_api_key'");
    check('API key encrypted at rest', !str_contains($raw, 'sk-ant-test-123'));
    check('API key decrypts', App::setting('anthropic_api_key') === 'sk-ant-test-123');
    check('crypto round-trip (unicode)', Crypto::decrypt(Crypto::encrypt('සිංහල 日本語')) === 'සිංහල 日本語');

    // Text helpers
    check('unicode word count', Text::words('ලස්සන මුදු සහ මාල') === 4);
    $copy = 'Our handcrafted gold rings are made to order in our Colombo studio using ethically sourced metals and conflict free stones. '
        . 'Every piece is finished by hand, inspected twice and delivered in a gift box with free insured shipping and lifetime resizing. '
        . 'Choose from solitaire, halo and eternity designs or work with our jewellers on a bespoke ring that tells your story.';
    $other = 'Silk scarves woven in small batches from mulberry silk, dyed with plant based colours and hemmed by hand for a soft drape. '
        . 'Each scarf arrives folded in tissue with care instructions, and every order supports the weavers who make them in our partner village.';
    $page = $otherPage = '';
    foreach (range(1, 10) as $i) { // page-length text, like the auditor compares
        $page .= "$copy Collection $i. ";
        $otherPage .= "$other Batch $i. ";
    }
    check('simhash flags near-duplicate page', Text::hamming(Text::simhash($page), Text::simhash($page . ' Order today.')) <= 3);
    check('simhash separates different pages', Text::hamming(Text::simhash($page), Text::simhash($otherPage)) > 3);

    // Crawler parsing
    $p = Crawler::parse('<html lang="si"><head><title>T</title><meta name="description" content="D"><link rel="canonical" href="/a"><meta name="robots" content="noindex"></head>'
        . '<body><h1>H</h1><img src="/x.jpg"><a href="/b">b</a><a href="https://other.test/">o</a>'
        . '<script type="application/ld+json">{"@type":"Product"}</script></body></html>', 'https://shop.test/a', []);
    check('parse title/desc/lang', $p['title'] === 'T' && $p['meta_description'] === 'D' && $p['lang'] === 'si');
    check('parse canonical absolute', $p['canonical'] === 'https://shop.test/a');
    check('parse noindex + missing alt', $p['noindex'] && count(array_filter($p['images'], fn ($i) => $i['alt'] === null || $i['alt'] === '')) === 1);
    check('parse links + schema', count($p['internal_links']) === 1 && count($p['external_links']) === 1 && in_array('Product', $p['schema_types'], true));

    // Site + change lifecycle
    $fake = new FakeConnector();
    Factory::$override = fn () => $fake;
    $sid = Db::insert('sites', ['domain' => 'shop.test', 'base_url' => 'https://shop.test/', 'platform' => 'fake', 'credentials' => '', 'config' => '{}', 'status' => 'running', 'created_at' => Db::now()]);
    $site = Site::find($sid);
    check('new site starts in review mode', (bool) $site->config('dry_run') === true);

    $state = $fake->read('page', '10');
    $desc = 'Handcrafted gold rings for every occasion, made to order and delivered with free insured shipping.';
    $id = ChangeManager::propose($site, 'page', '10', $state['url'], 'meta_description', $desc, $state, 'missing description', 'test');
    check('review mode: proposal waits', $id && ChangeManager::get($id)['status'] === 'proposed' && $fake->pages['10']['meta_description'] === '');
    check('cooldown blocks duplicate proposal', ChangeManager::propose($site, 'page', '10', $state['url'], 'meta_description', $desc . ' Now.', $state, 'x', 'test') === null);
    check('validation rejects short description', ChangeManager::propose($site, 'page', '10', $state['url'], 'seo_title', 'Hi', $state, 'x', 'test') === null);
    check('approve writes to site', ChangeManager::apply($site, $id, true) && $fake->pages['10']['meta_description'] === $desc);
    check('undo restores original', ChangeManager::revert($site, $id) && $fake->pages['10']['meta_description'] === '' && ChangeManager::get($id)['status'] === 'reverted');

    $rec = ChangeManager::propose($site, 'page', '10', $state['url'], 'content', '<p>New copy<script>alert(1)</script></p>', $state, 'thin', 'test');
    $row = ChangeManager::get($rec);
    check('unwritable field becomes recommendation', $row['status'] === 'recommended');
    check('AI HTML sanitised', !str_contains($row['new_value'], '<script'));

    $site->setConfig(['dry_run' => false, 'auto_apply_tier' => 'medium']);
    $site = Site::find($sid);
    $t = ChangeManager::propose($site, 'page', '10', $state['url'], 'seo_title', 'Gold Rings – Handcrafted & Insured | Shop', $state, 'ctr', 'test');
    check('automatic mode applies within tier', ChangeManager::get($t)['status'] === 'applied' && $fake->pages['10']['seo_title'] === 'Gold Rings – Handcrafted & Insured | Shop');
    check('emergency undo of last 24h', ChangeManager::revertSince($site, 24) === 1 && $fake->pages['10']['seo_title'] === 'Rings – Shop');

    $site->setConfig(['protected_urls' => 'https://shop.test/rings/']);
    $site = Site::find($sid);
    check('protected pages are never touched', ChangeManager::propose($site, 'page', '10', $state['url'], 'seo_title', 'Another Rings Title For Testing', $state, 'x', 'test') === null);

    // Dashboard tabs render without errors
    if (session_status() === PHP_SESSION_NONE) {
        $_SESSION = [];
    }
    foreach (['overview', 'review', 'changes', 'issues', 'activity', 'siteSettings'] as $tab) {
        ob_start();
        try {
            in_array($tab, ['issues', 'activity'], true) ? Views::$tab($site) : Views::$tab($site, 'csrf');
            $html = ob_get_clean();
            check("dashboard tab renders: $tab", strlen($html) > 50);
        } catch (Throwable $e) {
            ob_end_clean();
            check("dashboard tab renders: $tab (" . $e->getMessage() . ')', false);
        }
    }
} finally {
    array_map('unlink', glob("$data/*") ?: []);
    @rmdir($data);
}

echo $fail ? "\n$fail test(s) failed\n" : "\nAll app tests passed\n";
exit($fail ? 1 : 0);
