<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One call the listing helper made to Claude or Gemini (App\Services\Ai\Assistant): what for, the tokens
 * and searches it used, and the estimated cost in US dollars. No photo, prompt or answer is kept here.
 */
class AiUsage extends Model
{
    protected $table = 'ai_usage';

    protected $fillable = ['user_id', 'ai_listing_id', 'step', 'service', 'model', 'input_tokens', 'output_tokens', 'searches', 'cost_usd', 'ok', 'failure'];

    protected $casts = [
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'searches' => 'integer',
        'cost_usd' => 'decimal:5',
        'ok' => 'boolean',
    ];

    /** @return BelongsTo<User, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
