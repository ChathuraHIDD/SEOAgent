<?php
// Minimal WordPress stubs – enough to load every class and exercise pure logic.
define('ABSPATH', '/tmp/'); define('DAY_IN_SECONDS', 86400); define('HOUR_IN_SECONDS', 3600); define('WEEK_IN_SECONDS', 604800); define('MB_IN_BYTES', 1048576);
$GLOBALS['opts'] = [];
function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
function get_bloginfo($k = '') { return 'Test Store'; }
function wp_strip_all_tags($s) { return trim(strip_tags(preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $s))); }
function strip_shortcodes($s) { return preg_replace('/\[[^\]]+\]/', '', $s); }
function sanitize_title($s) { return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $s), '-')); }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function wp_kses_post($s) { return $s; }
function get_post_status($id) { return $id < 100 ? 'publish' : false; }
function home_url($p = '') { return 'https://shop.example.com' . $p; }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
require $argv[1] . '/vendor/autoload.php';

$fail = 0;
function check($label, $cond) { global $fail; echo ($cond ? "PASS" : "FAIL") . "  $label\n"; if (!$cond) $fail++; }

// 1. Every class file loads (catches namespace / class-name / syntax-at-load errors).
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1] . '/includes'));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $rel = substr($f->getPathname(), strlen($argv[1] . '/includes/'), -4);
    $class = 'SEOAgent\\' . str_replace('/', '\\', $rel);
    check("autoload $class", class_exists($class));
}

use SEOAgent\Text; use SEOAgent\Metrics; use SEOAgent\Settings;

// 2. Multilingual word counting.
check('words: english', Text::words('<p>Hand made silk scarf.</p>') === 4);
check('words: sinhala', Text::words('සිල්ක් ස්කාෆ් අතින් සාදන ලද') === 5);
check('words: japanese (CJK ~2 chars/word)', Text::words('手作りのシルクスカーフ') === 6);
check('words: ignores scripts', Text::words('<script>var a=1;</script>Hello world') === 2);

// 3. SimHash near-duplicate detection.
$a = str_repeat('Our premium leather handbag is crafted in Italy from full grain leather with brass hardware. ', 8);
$b = $a . ' Free delivery.';
$c = str_repeat('Silk scarves printed with botanical illustrations, finished with hand rolled edges in Como. ', 8);
check('simhash: near-duplicates are close', Text::hamming(Text::simhash($a), Text::simhash($b)) <= 3);
check('simhash: different texts are far', Text::hamming(Text::simhash($a), Text::simhash($c)) > 10);

// 4. CTR curve and URL normalisation.
check('expected ctr pos1 > pos5 > pos15', Metrics::expected_ctr(1) > Metrics::expected_ctr(5) && Metrics::expected_ctr(5) > Metrics::expected_ctr(15));
check('normalize url', Metrics::normalize('https://Shop.example.com/Bags/#reviews') === 'https://shop.example.com/bags');

// 5. Settings helpers.
update_option('seo_agent_settings', ['competitors' => "https://www.Rival.com/shop\nother.co.uk\n\n", 'protected_ids' => '12, 40 ,x']);
check('competitor domains parsed', Settings::competitor_domains() === ['rival.com', 'other.co.uk']);
check('protected ids parsed', Settings::protected_ids() === [12, 40]);
check('agent disabled & dry-run by default', Settings::get('enabled') === false && Settings::get('dry_run') === true);

// 6. ChangeManager validation & sanitisation (private methods).
$cm = new ReflectionClass(SEOAgent\ChangeManager::class);
$validate = $cm->getMethod('validate'); $sanitize = $cm->getMethod('sanitize');
update_option('seo_agent_settings', ['banned_phrases' => 'cheap, guaranteed']);
check('title too long rejected', $validate->invoke(null, 'seo_title', str_repeat('x', 80), '') !== null);
check('good title accepted', $validate->invoke(null, 'seo_title', 'Italian Leather Handbags | Test Store', '') === null);
check('banned phrase rejected', $validate->invoke(null, 'meta_description', str_repeat('Lovely bags at cheap prices for you. ', 3), '') !== null);
check('banned phrase already in original allowed', $validate->invoke(null, 'meta_description', str_repeat('Lovely bags at cheap prices for you. ', 3), 'cheap') === null);
$old = '<p>' . str_repeat('word ', 200) . '</p><a href="/x">x</a><img src="a.jpg">';
check('content rewrite that guts page rejected', $validate->invoke(null, 'content', '<p>short</p><a href="/x">x</a><img src="a.jpg">', $old) !== null);
check('content rewrite dropping links rejected', $validate->invoke(null, 'content', '<p>' . str_repeat('word ', 220) . '</p><img src="a.jpg">', $old) !== null);
check('good content rewrite accepted', $validate->invoke(null, 'content', '<p>' . str_repeat('word ', 230) . '</p><a href="/x">x</a><img src="a.jpg">', $old) === null);
check('faq json normalised', json_decode($sanitize->invoke(null, 'faq', '[{"question":"Q?","answer":"A."},{"question":""}]'), true) === [['question' => 'Q?', 'answer' => 'A.']]);
check('related keeps only published ids, max 6', json_decode($sanitize->invoke(null, 'related', '[1,2,500,3,4,5,6,7]'), true) === [1, 2, 3, 4, 5, 6]);
check('invalid faq json rejected', $sanitize->invoke(null, 'faq', 'not json') === null);
check('title html stripped', $sanitize->invoke(null, 'seo_title', "<b>Silk</b>\n  Scarves") === 'Silk Scarves');

// 7. Optimizer response schema is a valid strict structured-output schema.
$opt = (new ReflectionClass(SEOAgent\Agents\Optimizer::class))->newInstanceWithoutConstructor();
$schema = (new ReflectionMethod($opt, 'schema'))->invoke($opt, ['seo_title', 'faq']);
$walk = function ($s) use (&$walk) { if (($s['type'] ?? '') === 'object') { if (($s['additionalProperties'] ?? null) !== false) return false; if (array_diff(array_keys($s['properties']), $s['required'])) return false; foreach ($s['properties'] as $p) if (!$walk($p)) return false; } if (($s['type'] ?? '') === 'array') return $walk($s['items']); return true; };
check('optimizer schema strict (all objects closed, all keys required)', $walk($schema));

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
