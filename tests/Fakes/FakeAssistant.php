<?php

namespace Tests\Fakes;

use Anthropic\Core\Exceptions\AuthenticationException;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Assistant;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * The listing helper's Assistant with Claude replaced: no test ever reaches Anthropic. Everything else
 * (usage rows, the budget, error messages, Gemini through Http::fake) is the real code.
 *
 * Bind it with $this->app->instance(Assistant::class, $fake = FakeAssistant::make()).
 */
class FakeAssistant extends Assistant
{
    /** @var list<array<string, mixed>|AiUnavailable> answers to give, in order (a decoded JSON answer or a failure) */
    public array $answers = [];

    /** @var list<array<string, mixed>> what was sent to claudeMessage() */
    public array $sent = [];

    /** @var list<array{text: string, sources: list<array{url: string, title: string}>}|AiUnavailable> web searches to give, in order */
    public array $searches = [];

    /** @var list<string> prompts sent to claudeSearch() */
    public array $searched = [];

    /** Key check: true accepts, false refuses (as Anthropic does with a 401). */
    public bool $acceptKey = true;

    /** @var list<string> keys that were checked */
    public array $checked = [];

    public int $inTokens = 2000;

    public int $outTokens = 500;

    public static function make(): self
    {
        return app(self::class);
    }

    protected function claudeMessage(array $args, string $key, int $timeout): array
    {
        $this->sent[] = $args;
        $next = array_shift($this->answers) ?? ['note' => 'no answer queued'];
        if ($next instanceof AiUnavailable) {
            throw $next;
        }
        $this->settings->markKey('claude', 'ok');

        return ['text' => json_encode($next), 'stop' => 'end_turn', 'model' => (string) $args['model'], 'in' => $this->inTokens, 'out' => $this->outTokens];
    }

    /** @var list<string|null> the site each search was allowed to open itself */
    public array $opened = [];

    protected function claudeSearch(string $instructions, string $prompt, int $maxSearches, string $key, string $model, int $timeout, ?string $openSite = null): array
    {
        $this->opened[] = $openSite;
        $this->searched[] = $prompt;
        $next = array_shift($this->searches) ?? ['text' => '', 'sources' => []];
        if ($next instanceof AiUnavailable) {
            throw $next;
        }

        return ['text' => $next['text'], 'model' => $model, 'in' => 30000, 'out' => 1500, 'searches' => 3, 'sources' => $next['sources']];
    }

    protected function claudeCheck(string $key, string $model): void
    {
        $this->checked[] = $key;
        if (! $this->acceptKey) {
            $body = ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']];

            throw new AuthenticationException(request: new Request('GET', 'https://api.anthropic.com/v1/models/'.$model), response: new Response(401, [], (string) json_encode($body)), body: $body);
        }
    }
}
