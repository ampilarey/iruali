<?php

namespace App\Services\Ai;

/**
 * One answer from Claude or Gemini: the data in the shape that was asked for, and what it used.
 */
class AiAnswer
{
    /**
     * @param  array<string, mixed>  $data  the decoded answer (structured), or ['text' => …] for a plain one
     * @param  list<array{url: string, title: string}>  $sources  web pages the search returned (web look-up only)
     */
    public function __construct(
        public readonly array $data,
        public readonly string $service,
        public readonly string $model,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $searches = 0,
        public readonly float $cost = 0.0,
        public readonly array $sources = [],
    ) {}
}
