<?php

namespace App\Business\Models;

/** A linked seller's item matched to one of this shop's own, remembered after the first bill (part 12). */
class ItemMap extends BusinessModel
{
    protected $table = 'biz_item_maps';

    protected $fillable = ['from_shop_id', 'their_item', 'item_id'];
}
