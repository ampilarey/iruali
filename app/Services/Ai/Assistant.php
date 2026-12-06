<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\AiUsage;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place the listing helper talks to Claude or Google Gemini (docs/AI_LISTING_BUILD.md, Part 1).
 *
 * ask() takes instructions, the thing to work on, pictures, and the JSON shape the answer must have, and
 * returns the answer decoded. Claude is called through the official SDK (anthropic-ai/sdk) with
 * structured output and the server-side fallback, Gemini through its generateContent REST call, as Bake &
 * Grill's Assistant does. Every call, answered or not, is a row in ai_usage with its tokens and an
 * estimated cost (AiBudget). A refused key is remembered (AiSettings::markKey) so the admin page and the
 * ready checks can say so. Failures are an AiUnavailable with a plain message.
 *
 * Tests never reach either service: they bind a subclass that replaces claudeMessage()/claudeCheck(), and
 * Http::fake() for Gemini.
 */
class Assistant
{
    public function __construct(protected AiSettings $settings, protected AiBudget $budget) {}

    /**
     * @param  string  $step  what this call is for, kept in ai_usage: read, lookup, write, test
     * @param  array<string, mixed>  $schema  the JSON the answer must be (every field required)
     * @param  list<array{bytes: string, mime: string}>  $images  pictures to read
     * @param  string  $cached  text that is the same across calls (a category list): sent as its own cached part
     *
     * @throws AiUnavailable
     */
    public function ask(
        string $step,
        string $instructions,
        string $prompt,
        array $schema,
        array $images = [],
        ?User $shop = null,
        ?int $listingId = null,
        ?string $service = null,
        string $cached = '',
        int $maxTokens = 8000,
        int $timeout = 120,
        string $effort = 'medium',
    ): AiAnswer {
        $service ??= $this->settings->service();
        $key = $this->settings->key($service);
        $model = $this->settings->model($service);
        if ($key === '') {
            throw new AiUnavailable('The listing helper is not set up yet: an admin adds a key under Admin → Listing helper.');
        }

        try {
            $answer = $service === 'gemini'
                ? $this->askGemini($instructions, $prompt, $schema, $images, $cached, $key, $model, $maxTokens, $timeout)
                : $this->askClaude($instructions, $prompt, $schema, $images, $cached, $key, $model, $maxTokens, $timeout, $effort);
        } catch (AiUnavailable $e) {
            $this->record($step, $service, $model, $shop, $listingId, 0, 0, 0, $e->getMessage());
            throw $e;
        }

        $cost = $this->record($step, $answer->service, $answer->model, $shop, $listingId, $answer->inputTokens, $answer->outputTokens, $answer->searches, null);

        return new AiAnswer($answer->data, $answer->service, $answer->model, $answer->inputTokens, $answer->outputTokens, $answer->searches, $cost, $answer->sources);
    }

    /**
     * Claude with its web search tool: a plain-text answer and the pages the searches returned
     * (docs/AI_LISTING_BUILD.md, Part 3). Only Claude can search.
     *
     * @throws AiUnavailable
     */
    public function search(string $instructions, string $prompt, int $maxSearches = 5, ?User $shop = null, ?int $listingId = null, int $timeout = 45, ?string $openSite = null): AiAnswer
    {
        $key = $this->settings->key('claude');
        $model = $this->settings->model('claude');
        if ($key === '' || $this->settings->keyStatus('claude') === 'refused') {
            throw new AiUnavailable('Looking products up online needs a working Claude key.');
        }

        try {
            $result = $this->claudeSearch($instructions, $prompt, $maxSearches, $key, $model, $timeout, $openSite);
        } catch (AiUnavailable $e) {
            $this->record('lookup', 'claude', $model, $shop, $listingId, 0, 0, 0, $e->getMessage());
            throw $e;
        }
        $cost = $this->record('lookup', 'claude', $result['model'], $shop, $listingId, $result['in'], $result['out'], $result['searches'], null);

        return new AiAnswer(['text' => $result['text']], 'claude', $result['model'], $result['in'], $result['out'], $result['searches'], $cost, $result['sources']);
    }

    /**
     * Whether a key works, by asking the service about the model (free; no text is generated).
     *
     * @return string|null a warning when the key works but the model name is not known
     *
     * @throws AiUnavailable when the key is refused or the service cannot be reached
     */
    public function check(string $service, string $key, ?string $model = null): ?string
    {
        $model ??= $this->settings->model($service);
        if ($service === 'gemini') {
            return $this->checkGemini($key, $model);
        }

        try {
            $this->claudeCheck($key, $model);
        } catch (AuthenticationException|PermissionDeniedException) {
            throw new AiUnavailable('Anthropic did not accept this key. Copy the whole key from console.anthropic.com → API keys.');
        } catch (NotFoundException) {
            return "The key works, but Claude does not know the model \"{$model}\". Clear the model box to use the usual one.";
        } catch (APIConnectionException $e) {
            Log::warning('Listing helper: Claude could not be reached', ['error' => $e->getMessage()]);
            throw new AiUnavailable('Anthropic could not be reached. Try again in a minute.', retry: true);
        } catch (APIStatusException $e) {
            throw new AiUnavailable('Anthropic answered with an error ('.((int) ($e->status ?? 0)).'). Try again in a minute.', retry: true);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{bytes: string, mime: string}>  $images
     */
    protected function askClaude(string $instructions, string $prompt, array $schema, array $images, string $cached, string $key, string $model, int $maxTokens, int $timeout, string $effort): AiAnswer
    {
        $content = [];
        foreach ($images as $image) {
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $image['mime'], 'data' => base64_encode($image['bytes'])]];
        }
        $content[] = ['type' => 'text', 'text' => $prompt];

        $system = [['type' => 'text', 'text' => $instructions]];
        if ($cached !== '') {
            $system[] = ['type' => 'text', 'text' => $cached];
        }
        // The instructions (and a list such as the categories) are the same for every listing: cached.
        $system[array_key_last($system)]['cacheControl'] = ['type' => 'ephemeral'];

        $message = $this->claudeMessage([
            'maxTokens' => $maxTokens,
            'messages' => [['role' => 'user', 'content' => $content]],
            'model' => $model,
            'system' => $system,
            'outputConfig' => ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        ], $key, $timeout);

        if ($message['stop'] === 'refusal') {
            throw new AiUnavailable('The helper would not do this one. Please fill the product in by hand.');
        }
        if ($message['stop'] === 'max_tokens') {
            throw new AiUnavailable('The answer was too long. Try fewer photos.');
        }
        $data = json_decode($message['text'], true);
        if (! is_array($data)) {
            throw new AiUnavailable('The helper gave no answer. Try again.', retry: true);
        }

        return new AiAnswer($data, 'claude', $message['model'], $message['in'], $message['out']);
    }

    /**
     * One Messages API call through the SDK. Tests replace this method.
     *
     * @param  array<string, mixed>  $args  named arguments for messages->create()
     * @return array{text: string, stop: ?string, model: string, in: int, out: int}
     *
     * @throws AiUnavailable
     */
    protected function claudeMessage(array $args, string $key, int $timeout): array
    {
        try {
            $message = $this->client($key)->beta->messages->create(
                maxTokens: (int) $args['maxTokens'],
                messages: (array) $args['messages'],
                model: (string) $args['model'],
                system: (array) $args['system'],
                outputConfig: (array) $args['outputConfig'],
                // If the model declines, the API tries its fallback model within the same call.
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
                // No retry inside the call: the queued job has its own time limit and tries again itself
                requestOptions: ['timeout' => (float) $timeout, 'maxRetries' => 0],
            );
        } catch (Throwable $e) {
            throw $this->claudeError($e, (string) $args['model']);
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        $this->settings->markKey('claude', 'ok');

        return [
            'text' => $text,
            'stop' => $message->stopReason,
            'model' => (string) $message->model,
            'in' => $this->inputTokens($message->usage),
            'out' => (int) $message->usage->outputTokens,
        ];
    }

    /**
     * Claude with the web search tool, until it ends its turn (a turn the API paused is sent back so it
     * carries on, at most twice). Tests replace this method.
     *
     * @return array{text: string, model: string, in: int, out: int, searches: int, sources: list<array{url: string, title: string}>}
     *
     * @throws AiUnavailable
     */
    protected function claudeSearch(string $instructions, string $prompt, int $maxSearches, string $key, string $model, int $timeout, ?string $openSite = null): array
    {
        $tools = [['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => $maxSearches]];
        if ($openSite !== null && $openSite !== '') {
            // Lets the assistant open a page of that one site itself (Anthropic fetches it, not this server)
            $tools[] = ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'maxUses' => 2, 'allowedDomains' => [$openSite], 'maxContentTokens' => 40000];
        }

        $messages = [['role' => 'user', 'content' => $prompt]];
        $text = '';
        $in = $out = $searches = 0;
        $sources = [];
        $served = $model;

        // $timeout is for the whole look-up, paused turns included: the queued job has 85 seconds in all
        $started = microtime(true);
        for ($round = 0; $round < 3; $round++) {
            $left = $timeout - (microtime(true) - $started);
            if ($left < 8) {
                break;
            }
            try {
                $message = $this->client($key)->beta->messages->create(
                    maxTokens: 8000,
                    messages: $messages,
                    model: $model,
                    system: [['type' => 'text', 'text' => $instructions, 'cacheControl' => ['type' => 'ephemeral']]],
                    outputConfig: ['effort' => 'low'],
                    tools: $tools,
                    betas: ['server-side-fallback-2026-07-01'],
                    fallbacks: 'default',
                    requestOptions: ['timeout' => (float) $left, 'maxRetries' => 0],
                );
            } catch (Throwable $e) {
                throw $this->claudeError($e, $model);
            }
            $served = (string) $message->model;
            $in += $this->inputTokens($message->usage);
            $out += (int) $message->usage->outputTokens;
            $searches += (int) ($message->usage->serverToolUse->webSearchRequests ?? 0);

            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    $text .= $block->text;
                } elseif ($block->type === 'web_search_tool_result' && is_array($block->content)) {
                    foreach ($block->content as $result) {
                        if (is_object($result) && ($result->type ?? null) === 'web_search_result') {
                            $sources[] = ['url' => (string) $result->url, 'title' => (string) $result->title];
                        }
                    }
                } elseif ($block->type === 'web_fetch_tool_result' && is_object($block->content) && ($block->content->type ?? null) === 'web_fetch_result') {
                    $sources[] = ['url' => (string) $block->content->url, 'title' => ''];
                }
            }
            if ($message->stopReason === 'refusal') {
                throw new AiUnavailable('The helper would not look this product up.');
            }
            if ($message->stopReason !== 'pause_turn') {
                break;
            }
            // A paused turn goes back as it is, with no new user message: the API carries on where it stopped
            $messages[] = ['role' => 'assistant', 'content' => $message->content];
        }
        $this->settings->markKey('claude', 'ok');

        return ['text' => trim($text), 'model' => $served, 'in' => $in, 'out' => $out, 'searches' => $searches, 'sources' => $sources];
    }

    /** Tests replace this method. */
    protected function claudeCheck(string $key, string $model): void
    {
        $this->client($key)->models->retrieve($model, requestOptions: ['timeout' => 20.0, 'maxRetries' => 0]);
    }

    protected function client(string $key): Client
    {
        $base = trim((string) config('ai.anthropic_base_url'));

        return new Client(apiKey: $key, baseUrl: $base !== '' ? $base : null);
    }

    /** Input tokens priced as input: cache writes cost a quarter more, cache reads a tenth. */
    protected function inputTokens(object $usage): int
    {
        return (int) round(
            (int) ($usage->inputTokens ?? 0)
            + 1.25 * (int) ($usage->cacheCreationInputTokens ?? 0)
            + 0.1 * (int) ($usage->cacheReadInputTokens ?? 0)
        );
    }

    protected function claudeError(Throwable $e, string $model): AiUnavailable
    {
        if ($e instanceof AiUnavailable) {
            return $e;
        }
        if ($e instanceof AuthenticationException || $e instanceof PermissionDeniedException) {
            $this->settings->markKey('claude', 'refused');
            Log::warning('Listing helper: the Claude key was refused', ['error' => $e->getMessage()]);

            return new AiUnavailable('The Claude key was refused. An admin checks it under Admin → Listing helper.');
        }
        if ($e instanceof PaymentRequiredException) {
            return new AiUnavailable('The Anthropic account has no credit left. An admin adds credit at console.anthropic.com.');
        }
        if ($e instanceof RateLimitException) {
            return new AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true);
        }
        if ($e instanceof NotFoundException) {
            return new AiUnavailable("Claude does not know the model \"{$model}\". An admin clears the model box under Admin → Listing helper.");
        }
        if ($e instanceof APIConnectionException) {
            Log::warning('Listing helper: Claude could not be reached', ['error' => $e->getMessage()]);

            return new AiUnavailable('The helper could not be reached. Try again in a minute.', retry: true);
        }
        if ($e instanceof APIStatusException) {
            Log::warning('Listing helper: Claude failed', ['status' => $e->status ?? null, 'error' => $e->getMessage()]);

            return new AiUnavailable('The helper did not answer. Try again in a minute.', retry: ((int) ($e->status ?? 0)) >= 500);
        }
        report($e);

        return new AiUnavailable('The helper did not answer. Try again in a minute.', retry: true);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{bytes: string, mime: string}>  $images
     */
    protected function askGemini(string $instructions, string $prompt, array $schema, array $images, string $cached, string $key, string $model, int $maxTokens, int $timeout): AiAnswer
    {
        $parts = [];
        foreach ($images as $image) {
            $parts[] = ['inlineData' => ['mimeType' => $image['mime'], 'data' => base64_encode($image['bytes'])]];
        }
        $parts[] = ['text' => $prompt];
        $body = [
            'systemInstruction' => ['parts' => [['text' => trim($instructions."\n\n".$cached)]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => self::geminiSchema($schema),
                'maxOutputTokens' => $maxTokens,
                'thinkingConfig' => ['thinkingLevel' => 'low'],
            ],
        ];
        try {
            $res = $this->gemini($key, $model, $body, $timeout);
            // A model that does not take a thinking level says so: asked again without one.
            if ($res->status() === 400 && stripos((string) $res->json('error.message', ''), 'thinking') !== false) {
                unset($body['generationConfig']['thinkingConfig']);
                $res = $this->gemini($key, $model, $body, $timeout);
            }
        } catch (ConnectionException $e) {
            Log::warning('Listing helper: Gemini could not be reached', ['error' => $e->getMessage()]);
            throw new AiUnavailable('The helper could not be reached. Try again in a minute.', retry: true);
        }

        if (! $res->successful()) {
            throw $this->geminiError($res, $model);
        }
        $this->settings->markKey('gemini', 'ok');
        if ($res->json('promptFeedback.blockReason')) {
            throw new AiUnavailable('The helper would not do this one. Please fill the product in by hand.');
        }
        if ($res->json('candidates.0.finishReason') === 'MAX_TOKENS') {
            throw new AiUnavailable('The answer was too long. Try fewer photos.');
        }
        $text = '';
        foreach ((array) $res->json('candidates.0.content.parts', []) as $part) {
            // A part marked `thought` is the model's working, not its answer.
            if (is_array($part) && empty($part['thought']) && isset($part['text'])) {
                $text .= $part['text'];
            }
        }
        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new AiUnavailable('The helper gave no answer. Try again.', retry: true);
        }

        return new AiAnswer(
            $data,
            'gemini',
            (string) ($res->json('modelVersion') ?: $model),
            (int) $res->json('usageMetadata.promptTokenCount', 0),
            (int) $res->json('usageMetadata.candidatesTokenCount', 0) + (int) $res->json('usageMetadata.thoughtsTokenCount', 0),
        );
    }

    /** @param array<string, mixed> $body */
    protected function gemini(string $key, string $model, array $body, int $timeout): Response
    {
        return Http::withHeaders(['x-goog-api-key' => $key])->timeout($timeout)->connectTimeout(15)
            ->post($this->geminiBase().'/v1beta/models/'.rawurlencode($model).':generateContent', $body);
    }

    protected function checkGemini(string $key, string $model): ?string
    {
        try {
            $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(20)->connectTimeout(10)
                ->get($this->geminiBase().'/v1beta/models/'.rawurlencode($model));
        } catch (ConnectionException) {
            throw new AiUnavailable('Google could not be reached. Try again in a minute.', retry: true);
        }
        if ($res->successful()) {
            return null;
        }
        $said = (string) $res->json('error.message', '');
        if (in_array($res->status(), [401, 403], true) || stripos($said, 'API key') !== false) {
            throw new AiUnavailable('Google did not accept this key. Copy the whole key from aistudio.google.com → Get API key.');
        }
        if ($res->status() === 404) {
            return "The key works, but Google does not know the model \"{$model}\". Clear the model box to use the usual one.";
        }

        throw new AiUnavailable('Google answered with an error ('.$res->status().'). Try again in a minute.', retry: true);
    }

    protected function geminiError(Response $res, string $model): AiUnavailable
    {
        $status = $res->status();
        $said = (string) $res->json('error.message', '');
        Log::warning('Listing helper: Gemini failed', ['status' => $status, 'error' => mb_substr($said, 0, 300)]);
        if (in_array($status, [401, 403], true) || ($status === 400 && stripos($said, 'API key') !== false)) {
            $this->settings->markKey('gemini', 'refused');

            return new AiUnavailable('The Google key was refused. An admin checks it under Admin → Listing helper.');
        }

        return match (true) {
            $status === 429 => new AiUnavailable('The helper is busy just now, or the Google account is out of quota. Try again later.', retry: true),
            $status === 404 => new AiUnavailable("Google does not know the model \"{$model}\". An admin clears the model box under Admin → Listing helper."),
            $status >= 500 => new AiUnavailable('The helper did not answer. Try again in a minute.', retry: true),
            default => new AiUnavailable('The helper could not read these photos. Try clearer photos.'),
        };
    }

    protected function geminiBase(): string
    {
        return rtrim((string) config('ai.gemini_base_url', 'https://generativelanguage.googleapis.com'), '/');
    }

    /**
     * The schema in Gemini's dialect: type names in capitals and no `additionalProperties`.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function geminiSchema(array $schema): array
    {
        unset($schema['additionalProperties']);
        if (isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = strtoupper($schema['type']);
        }
        foreach ($schema['properties'] ?? [] as $name => $child) {
            $schema['properties'][$name] = self::geminiSchema($child);
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::geminiSchema($schema['items']);
        }

        return $schema;
    }

    /** One ai_usage row; returns the estimated cost in US dollars. */
    protected function record(string $step, string $service, string $model, ?User $shop, ?int $listingId, int $in, int $out, int $searches, ?string $failure): float
    {
        $cost = $this->budget->estimate($service, $model, $in, $out, $searches);
        AiUsage::create([
            'user_id' => $shop?->id,
            'ai_listing_id' => $listingId,
            'step' => $step,
            'service' => $service,
            'model' => mb_substr($model, 0, 100),
            'input_tokens' => $in,
            'output_tokens' => $out,
            'searches' => $searches,
            'cost_usd' => $cost,
            'ok' => $failure === null,
            'failure' => $failure === null ? null : mb_substr($failure, 0, 255),
        ]);
        $this->budget->alertIfReached();

        return $cost;
    }
}
