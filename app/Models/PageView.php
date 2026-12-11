<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A storefront page seen by an anonymised visitor (VisitorStats).
 */
class PageView extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['day', 'session_hash', 'account_hash', 'path', 'area', 'who', 'island_id', 'product_id', 'source', 'source_host', 'device', 'created_at'];

    // day stays the plain Y-m-d text it is stored as (a date cast would add a time, and no longer match)
    protected $casts = ['created_at' => 'datetime'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
