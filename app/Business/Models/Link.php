<?php

namespace App\Business\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** This shop's side of a trade connection with another iruali shop (part 12). */
class Link extends BusinessModel
{
    protected $table = 'biz_links';

    protected $fillable = ['party_id', 'other_shop_id', 'status', 'code_hash', 'linked_at', 'ended_at'];

    protected $casts = ['linked_at' => 'datetime', 'ended_at' => 'datetime'];

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<User, $this> */
    public function otherShop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'other_shop_id');
    }
}
