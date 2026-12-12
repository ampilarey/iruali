<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something typed in the shop's search box, with how many products it found (VisitorStats).
 */
class SiteSearch extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['day', 'session_hash', 'term', 'results', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
