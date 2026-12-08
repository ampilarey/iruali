<?php

namespace App\Business\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bill or a payment another linked shop sent, waiting for this shop to confirm or question (part 12). */
class InboxItem extends BusinessModel
{
    protected $table = 'biz_inbox';

    protected $fillable = ['from_shop_id', 'kind', 'source_id', 'payload', 'status', 'note', 'result_id'];

    protected $casts = ['payload' => 'array'];

    /** @return BelongsTo<User, $this> */
    public function fromShop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_shop_id');
    }
}
