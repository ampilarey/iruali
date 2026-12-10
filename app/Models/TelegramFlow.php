<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A guided Business tools entry in progress in one Telegram chat (App\Services\Telegram\BusinessFlows). */
class TelegramFlow extends Model
{
    protected $fillable = ['chat_id', 'from_id', 'shop_id', 'flow', 'step', 'data', 'misses', 'expires_at'];

    protected $casts = ['data' => 'array', 'expires_at' => 'datetime', 'misses' => 'integer'];

    /** @return BelongsTo<User, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shop_id');
    }
}
