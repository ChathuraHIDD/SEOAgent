<?php

namespace SEOAgent;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Thin wrapper around the official Anthropic PHP SDK.
 *
 * - Every call returns schema-validated JSON (structured outputs).
 * - Server-side refusal fallbacks are enabled.
 * - Daily call limits and a monthly USD budget are enforced before each call.
 * - The system prompt (brand rules + playbook) is cached between calls.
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

    public function available(): bool
    {
        return (string) Settings::get('anthropic_api_key') !== '';
    }

    /**
     * Ask Claude for a JSON object that matches $schema.
     *
     * @param string $task    short label for logs / budget tracking
     * @param string|array $prompt  the user-turn content (text, or content blocks incl. images)
     * @param array  $schema  JSON schema (object, additionalProperties false, all keys required)
     * @param string $effort  low | medium | high | xhigh
     * @return array|null     decoded JSON, or null when refused / over budget / failed
     */
    public function json(string $task, string|array $prompt, array $schema, string $effort = 'medium', int $maxTokens = 16000): ?array
    {
        if (!$this->available()) {
            Log::warn('llm', 'No Anthropic API key configured; skipping ' . $task);
            return null;
        }
        if (!$this->within_budget()) {
            Log::warn('llm', 'Daily call limit or monthly budget reached; skipping ' . $task);
            return null;
        }

        $model = (string) Settings::get('model', 'claude-opus-5-5');

        try {
            $message = $this->client()->beta->messages->create(
                maxTokens: $maxTokens,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: $model,
                system: [[
                    'type'         => 'text',
                    'text'         => $this->system_prompt(),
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
        } catch (\Anthropic\Core\Exceptions\RateLimitException $e) {
            Log::warn('llm', "Rate limited during $task; will retry next cycle.");
            return null;
        } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
            Log::error('llm', "API error during $task: " . $e->getMessage());
            return null;
        } catch (\Anthropic\Core\Exceptions\APIConnectionException $e) {
            Log::error('llm', "Connection error during $task: " . $e->getMessage());
            return null;
        }

        $this->record_usage($model, (int) ($message->usage->inputTokens ?? 0)
            + (int) ($message->usage->cacheCreationInputTokens ?? 0), (int) ($message->usage->outputTokens ?? 0),
            (int) ($message->usage->cacheReadInputTokens ?? 0));

        if ($message->stopReason === 'refusal') {
            Log::warn('llm', "Model declined task $task.");
            return null;
        }
        if ($message->stopReason === 'max_tokens') {
            Log::warn('llm', "Output truncated for $task (max_tokens).");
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
        Log::error('llm', "No JSON returned for $task.");
        return null;
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: (string) Settings::get('anthropic_api_key'),
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => 600.0]),
                'maxRetries'  => 2,
            ],
        );
    }

    /**
     * Stable system prompt (cached). Volatile data goes in the user turn.
     */
    private function system_prompt(): string
    {
        $s = Settings::all();
        $playbook = (string) get_option('seo_agent_playbook', '');

        return trim(<<<TXT
You are the in-house SEO specialist for the website "{$s['brand_name']}" ({$this->home()}).
You work autonomously: you analyse search data, competitors and page content, and you produce concrete, publishable improvements.

Business: {$s['business_summary']}
Target market: {$s['target_market']}

Brand voice (must be respected in every word you write):
{$s['brand_voice']}

Never use these phrases: {$s['banned_phrases']}

Principles:
- Write for people first. Match search intent precisely; never keyword-stuff.
- Preserve facts. Never invent prices, specifications, materials, awards, reviews, guarantees or statistics that are not in the source content.
- Keep the premium tone. No clickbait, no ALL CAPS, no excessive punctuation or emoji.
- Write in the language of the page you are editing (given as "language"). Never translate a page into a different language.
- Optimise for classic search (Google, Bing) and for AI answer engines (Google AI Overviews, ChatGPT Search, Perplexity): clear entity names, direct answers near the top, factual specifics, scannable headings, FAQ answers that stand on their own.
- Meta titles: 30–60 characters, primary keyword near the start, brand at the end only if it fits.
- Meta descriptions: 120–155 characters, a specific benefit plus a soft call to action.
- Image alt text: describe the image literally and concisely (under 125 characters), include the product name when relevant.
- Prefer small, confident improvements over rewrites. If something is already good, leave it unchanged.

Lessons learned from previous changes on this site (apply them):
{$playbook}
TXT);
    }

    private function home(): string
    {
        return home_url('/');
    }

    // ---- budget -------------------------------------------------------------

    private function within_budget(): bool
    {
        $u = $this->usage();
        if ($u['calls_today'] >= (int) Settings::get('max_llm_calls_day', 150)) {
            return false;
        }
        return $u['usd_month'] < (float) Settings::get('monthly_budget_usd', 100);
    }

    public function usage(): array
    {
        $u = get_option('seo_agent_llm_usage', []);
        $today = gmdate('Y-m-d');
        $month = gmdate('Y-m');
        return [
            'calls_today' => ($u['day'] ?? '') === $today ? (int) $u['calls_today'] : 0,
            'usd_month'   => ($u['month'] ?? '') === $month ? (float) $u['usd_month'] : 0.0,
            'month'       => $month,
            'day'         => $today,
        ];
    }

    private function record_usage(string $model, int $input, int $output, int $cacheRead): void
    {
        [$pin, $pout] = self::PRICES[$model] ?? self::PRICES['claude-opus-5-5'];
        $usd = ($input * $pin + $cacheRead * $pin * 0.1 + $output * $pout) / 1_000_000;
        $u = $this->usage();
        update_option('seo_agent_llm_usage', [
            'day'         => $u['day'],
            'month'       => $u['month'],
            'calls_today' => $u['calls_today'] + 1,
            'usd_month'   => round($u['usd_month'] + $usd, 4),
        ], false);
    }
}
