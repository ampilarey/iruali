<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An order a visitor placed, with where they came from and the island they shop for (VisitorStats).
 */
class VisitorOrder extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['day', 'session_hash', 'order_id', 'total', 'source', 'island_id', 'who', 'created_at'];

    protected $casts = ['created_at' => 'datetime', 'total' => 'decimal:2'];
}
