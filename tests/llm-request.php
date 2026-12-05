<?php
define('ABSPATH', '/tmp/'); define('DAY_IN_SECONDS', 86400); define('HOUR_IN_SECONDS', 3600); define('WEEK_IN_SECONDS', 604800);
$GLOBALS['opts'] = ['seo_agent_settings' => ['anthropic_api_key' => 'sk-test', 'enabled' => true]];
function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
function get_bloginfo($k = '') { return 'Test Store'; }
function home_url($p = '') { return 'https://shop.example.com' . $p; }
function current_time() { return gmdate('Y-m-d H:i:s'); }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
class FakeWpdb { public $prefix = 'wp_'; public $logs = []; function insert($t, $r) { $this->logs[] = $r; } }
$GLOBALS['wpdb'] = new FakeWpdb();
require $argv[1] . '/vendor/autoload.php';

use GuzzleHttp\Handler\MockHandler; use GuzzleHttp\HandlerStack; use GuzzleHttp\Middleware; use GuzzleHttp\Psr7\Response;
$history = [];
$mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
    'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
    'content' => [['type' => 'text', 'text' => '{"analysis":"ok","primary_keyword":"silk scarf","changes":[],"alt_texts":[]}']],
    'usage' => ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 500],
]))]);
$stack = HandlerStack::create($mock); $stack->push(Middleware::history($history));
$client = new Anthropic\Client(apiKey: 'sk-test', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);

$llm = new SEOAgent\Llm();
(new ReflectionProperty($llm, 'client'))->setValue($llm, $client);
$out = $llm->json('test', [['type' => 'text', 'text' => 'hi'], ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => 'AAAA']]],
    ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a'], 'additionalProperties' => false], 'high');

$req = $history[0]['request']; $body = json_decode((string) $req->getBody(), true);
$ok = fn($l, $c) => print(($c ? 'PASS' : 'FAIL') . "  $l\n");
$ok('POST /v1/messages', str_ends_with($req->getUri()->getPath(), '/v1/messages'));
$ok('beta header server-side-fallback', str_contains($req->getHeaderLine('anthropic-beta'), 'server-side-fallback-2026-07-01'));
$ok('model claude-opus-5-5', $body['model'] === 'claude-opus-5-5');
$ok('fallbacks "default"', ($body['fallbacks'] ?? null) === 'default');
$ok('adaptive thinking', ($body['thinking']['type'] ?? '') === 'adaptive');
$ok('effort high', ($body['output_config']['effort'] ?? '') === 'high');
$ok('json_schema format', ($body['output_config']['format']['type'] ?? '') === 'json_schema');
$ok('system prompt cached (cache_control)', ($body['system'][0]['cache_control']['type'] ?? '') === 'ephemeral');
$ok('image block serialised with media_type', ($body['messages'][0]['content'][1]['source']['media_type'] ?? '') === 'image/png');
$ok('parsed JSON returned', ($out['primary_keyword'] ?? '') === 'silk scarf');
$u = $llm->usage(); $ok('usage recorded (1 call, cost > 0)', $u['calls_today'] === 1 && $u['usd_month'] > 0);
