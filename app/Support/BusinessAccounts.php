<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The people in shops' Business tools books that are linked to one iruali account. The one look-up
 * across shops; everything after it is read inside each shop's own books (BusinessContext), so it
 * lives outside app/Business.
 */
class BusinessAccounts
{
    /** @return list<array{shop_id: int, party_id: int}> */
    public static function for(int $userId): array
    {
        return DB::table('biz_parties')->where('user_id', $userId)->orderBy('shop_id')->get(['shop_id', 'id'])
            ->map(fn ($row) => ['shop_id' => (int) $row->shop_id, 'party_id' => (int) $row->id])->values()->all();
    }
}
