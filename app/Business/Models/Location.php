<?php

namespace App\Business\Models;

/** Where a shop keeps stock: a shop starts with one ("Main store"); several come later (docs/LATER.md). */
class Location extends BusinessModel
{
    protected $table = 'biz_locations';

    protected $fillable = ['name', 'archived'];

    protected $casts = ['archived' => 'boolean'];
}
