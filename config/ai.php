<?php

/*
|--------------------------------------------------------------------------
| The listing helper (docs/AI_LISTING_PLAN.md, docs/AI_LISTING_BUILD.md)
|--------------------------------------------------------------------------
|
| The keys are normally typed in Admin → Listing helper (kept encrypted in the settings table).
| The two .env keys below are only a fallback for a key nobody typed there. The price table is used
| for the spending estimate and the monthly limit only: it is not a bill. Check it against
| Anthropic's and Google's own price lists when a model is changed.
|
*/

return [
    'keys' => [
        'claude' => env('ANTHROPIC_API_KEY'),
        'gemini' => env('GEMINI_API_KEY'),
    ],

    'models' => [
        'claude' => env('AI_CLAUDE_MODEL', 'claude-opus-5-5'),
        'gemini' => env('AI_GEMINI_MODEL', 'gemini-flash-latest'),
    ],

    'gemini_base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
    'anthropic_base_url' => env('ANTHROPIC_BASE_URL'),

    // US dollars per million tokens: [in, out]. A model that is not listed is priced as its service's
    // usual model, so a typed model never makes the estimate zero.
    'prices' => [
        'claude-opus-5-5' => [4.00, 20.00],
        'claude-opus-5' => [5.00, 25.00],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-haiku-5-5' => [0.10, 0.50],
        'claude-fable-5-2' => [8.00, 40.00],
        // Google's prices change often and differ by model: an estimate, check Google's price list.
        'gemini-flash-latest' => [0.30, 2.50],
    ],

    // Claude's web search is charged per search on top of tokens (US dollars per 1,000 searches).
    // Check Anthropic's price list; used for the estimate only.
    'web_search_per_1000' => 10.00,
];
