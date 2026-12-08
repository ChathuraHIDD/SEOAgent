<?php

namespace SEOAgentApp;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Claude via the official Anthropic PHP SDK.
 * Structured JSON outputs, refusal fallbacks, cached per-site system prompt, global call/budget limits.
 */
final class Llm
{
    /** USD per million tokens [input, output] – used only for the budget guard. */
    private const PRICES = [
        'claude-opus-5-5'   => [4.0, 20.0],
        'claude-sonnet-5-5' => [2.0, 10.0],
        'claude-haiku-5-5'  => [0.10, 0.50],
        'claude-fable-5-2'  => [8.0, 40.0],
    ];

    private ?Client $client = null;

    public function __construct(private ?Site $site = null)
    {
    }

    public function available(): bool
    {
        return (string) App::setting('anthropic_api_key') !== '';
    }

    /**
     * @param string|array $prompt text, or content blocks (incl. images)
     * @return array|null decoded JSON matching $schema, or null (refused, over budget, failed)
     */
    public function json(string $task, string|array $prompt, array $schema, string $effort = 'medium', int $maxTokens = 16000): ?array
    {
        $sid = $this->site?->id();
        if (!$this->available()) {
            Log::warn($sid, 'llm', "No Anthropic API key configured; skipping $task.");
            return null;
        }
        if (!$this->withinBudget()) {
            Log::warn($sid, 'llm', "Daily call limit or monthly budget reached; skipping $task.");
            return null;
        }
        $model = (string) App::setting('model');

        try {
            $message = $this->client()->beta->messages->create(
                maxTokens: $maxTokens,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: $model,
                system: [[
                    'type'         => 'text',
                    'text'         => $this->systemPrompt(),
                    'cacheControl' => ['type' => 'ephemeral'],
                ]],
                thinking: ['type' => 'adaptive'],
                outputConfig: [
                    'effort' => $effort,
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (\Anthropic\Core\Exceptions\RateLimitException) {
            Log::warn($sid, 'llm', "Rate limited during $task; will retry next cycle.");
            return null;
        } catch (\Anthropic\Core\Exceptions\AuthenticationException) {
            Log::error($sid, 'llm', 'The Anthropic API key was rejected. Check it under Settings.');
            return null;
        } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
            Log::error($sid, 'llm', "API error during $task: " . $e->getMessage());
            return null;
        } catch (\Anthropic\Core\Exceptions\APIConnectionException $e) {
            Log::error($sid, 'llm', "Connection error during $task: " . $e->getMessage());
            return null;
        }

        $u = $message->usage;
        $this->recordUsage($model, (int) $u->inputTokens + (int) ($u->cacheCreationInputTokens ?? 0), (int) $u->outputTokens, (int) ($u->cacheReadInputTokens ?? 0));

        if ($message->stopReason === 'refusal') {
            Log::warn($sid, 'llm', "Model declined task $task.");
            return null;
        }
        if ($message->stopReason === 'max_tokens') {
            Log::warn($sid, 'llm', "Output truncated for $task (max_tokens).");
            return null;
        }
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);
                if (is_array($data)) {
                    return $data;
                }
            }
        }
        Log::error($sid, 'llm', "No JSON returned for $task.");
        return null;
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: (string) App::setting('anthropic_api_key'),
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => 600.0]),
                'maxRetries'  => 2,
            ],
        );
    }

    /** Stable per-site system prompt (cached); volatile data goes in the user turn. */
    private function systemPrompt(): string
    {
        $s = $this->site;
        if (!$s) {
            return 'You are an expert SEO specialist.';
        }
        $c = $s->config();
        $playbook = (string) (Db::value('SELECT value FROM settings WHERE key=?', ['playbook_' . $s->id()]) ?? '');
        $playbook = $playbook !== '' ? (string) json_decode($playbook, true) : '(none yet)';

        return trim(<<<TXT
You are the in-house SEO specialist for the website "{$s->brandName()}" ({$s->baseUrl()}), platform: {$s->platform()}.
You work autonomously: you analyse search data, competitors and page content, and you produce concrete, publishable improvements.

Business: {$c['business_summary']}
Target market: {$c['target_market']}

Brand voice (must be respected in every word you write):
{$c['brand_voice']}

Never use these phrases: {$c['banned_phrases']}

Principles:
- Write for people first. Match search intent precisely; never keyword-stuff.
- Preserve facts. Never invent prices, specifications, materials, awards, reviews, guarantees or statistics that are not in the source content.
- Keep the brand's tone. No clickbait, no ALL CAPS, no excessive punctuation or emoji.
- Write in the language of the page you are editing (given as "language"). Never translate a page into a different language.
- Optimise for classic search (Google, Bing) and AI answer engines (Google AI Overviews, ChatGPT Search, Perplexity): clear entity names, direct answers near the top, factual specifics, scannable headings.
- Meta titles: 30–60 characters, primary keyword near the start. Meta descriptions: 120–155 characters, a specific benefit plus a soft call to action.
- Image alt text: literal and concise (under 125 characters), include the product name when relevant.
- Prefer small, confident improvements over rewrites. If something is already good, leave it unchanged.

Lessons learned from previous changes on this site (apply them):
{$playbook}
TXT);
    }

    // ---- budget (global across all sites) ---------------------------------------

    private function withinBudget(): bool
    {
        $u = self::usage();
        return $u['calls_today'] < (int) App::setting('max_llm_calls_day')
            && $u['usd_month'] < (float) App::setting('monthly_budget_usd');
    }

    public static function usage(): array
    {
        $u = App::setting('llm_usage') ?: [];
        $today = gmdate('Y-m-d');
        $month = gmdate('Y-m');
        return [
            'calls_today' => ($u['day'] ?? '') === $today ? (int) $u['calls_today'] : 0,
            'usd_month'   => ($u['month'] ?? '') === $month ? (float) $u['usd_month'] : 0.0,
            'day'         => $today,
            'month'       => $month,
        ];
    }

    private function recordUsage(string $model, int $input, int $output, int $cacheRead): void
    {
        [$pin, $pout] = self::PRICES[$model] ?? self::PRICES['claude-opus-5-5'];
        $usd = ($input * $pin + $cacheRead * $pin * 0.1 + $output * $pout) / 1_000_000;
        $u = self::usage();
        App::setSetting('llm_usage', [
            'day' => $u['day'], 'month' => $u['month'],
            'calls_today' => $u['calls_today'] + 1,
            'usd_month' => round($u['usd_month'] + $usd, 4),
        ]);
    }
}
