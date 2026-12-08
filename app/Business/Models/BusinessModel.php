<?php

namespace App\Business\Models;

use App\Business\Support\OfShop;
use Illuminate\Database\Eloquent\Model;

/**
 * What every Business tools model extends: kept to one shop by OfShop (docs/BUSINESS_TOOLS_BUILD.md →
 * "One scope for every model"). Its tables start with biz_ and carry shop_id.
 */
abstract class BusinessModel extends Model
{
    use OfShop;
}
