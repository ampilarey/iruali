<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Models\Setting;
use App\Business\Support\Num;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CurrentShop;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;

/** What every Business tools page controller shares: the shop, and its settings once set up. */
abstract class BusinessController extends Controller
{
    protected function shop(): User
    {
        return CurrentShop::get();
    }

    /** The shop's settings; a shop that has not done the set-up page is sent there first. */
    protected function settings(): Setting
    {
        return Setting::current() ?? throw new HttpResponseException(redirect()->route('seller.business.setup'));
    }

    /** @return Collection<int, Account> */
    protected function moneyAccounts(): Collection
    {
        return Account::query()->where('is_money', true)->where('archived', false)->orderBy('sort')->get();
    }

    /**
     * The form's filled lines as DocService takes them; empty rows are skipped.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return list<array{item_id: ?int, description: ?string, quantity: int, unit_price: ?int, gst: bool}>
     */
    protected function lines(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $hasWhat = ! empty($row['item_id']) || trim((string) ($row['description'] ?? '')) !== '';
            if (! $hasWhat && empty($row['quantity']) && empty($row['unit_price'])) {
                continue;
            }
            $lines[] = [
                'item_id' => ! empty($row['item_id']) ? (int) $row['item_id'] : null,
                'description' => isset($row['description']) ? (string) $row['description'] : null,
                'quantity' => Num::toInt((string) ($row['quantity'] ?? '0'), Num::QUANTITY),
                'unit_price' => isset($row['unit_price']) && $row['unit_price'] !== '' ? Num::toInt((string) $row['unit_price'], Num::MONEY) : null,
                'gst' => (bool) ($row['gst'] ?? false),
            ];
        }

        return $lines;
    }
}
