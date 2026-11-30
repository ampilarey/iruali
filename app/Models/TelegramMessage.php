<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message sent (or not) to a connected Telegram chat: the log on Admin → Telegram.
 */
class TelegramMessage extends Model
{
    /** @return BelongsTo<TelegramLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(TelegramLink::class, 'telegram_link_id');
    }
}
