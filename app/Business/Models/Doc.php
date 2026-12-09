<?php

namespace App\Business\Models;

use App\Business\Support\Num;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A purchase from a supplier (part 4) or an invoice to a customer (part 5). Posted through DocService,
 * which numbers it, moves its stock and books it in one go; changed only by voiding it.
 */
class Doc extends BusinessModel
{
    public const KINDS = ['purchase', 'sale'];

    protected $table = 'biz_docs';

    protected $fillable = ['kind', 'party_id', 'date', 'due_date', 'supplier_ref', 'location_id', 'note', 'source_type', 'source_id', 'created_by'];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date',
        'voided_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'gst' => 'decimal:2',
        'total' => 'decimal:2',
        'paid' => 'decimal:2',
        'issued_details' => 'array',
    ];

    /** @return HasMany<DocLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(DocLine::class)->orderBy('sort')->orderBy('id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return HasMany<PaymentDoc, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PaymentDoc::class);
    }

    /**
     * The shop's part of a marketplace order, for an online sale (part 10).
     *
     * @return BelongsTo<\App\Models\SellerOrder, $this>
     */
    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(\App\Models\SellerOrder::class, 'source_id');
    }

    /** An online sale (part 10): made from a paid marketplace order, changed only by its order. */
    public function isOnline(): bool
    {
        return $this->source_type === \App\Business\Listings\OnlineSales::SOURCE;
    }

    public function totalLaari(): int
    {
        return Num::toInt((string) $this->total, Num::MONEY);
    }

    /** What is still to pay on it, in laari (zero once voided). */
    public function openLaari(): int
    {
        return $this->status === 'posted' ? max(0, $this->totalLaari() - Num::toInt((string) $this->paid, Num::MONEY)) : 0;
    }

    /** Days past its due date today (zero when not due yet or paid). */
    public function daysLate(): int
    {
        if ($this->openLaari() === 0 || $this->due_date === null || ! $this->due_date->isPast() || $this->due_date->isToday()) {
            return 0;
        }

        return (int) $this->due_date->diffInDays(today());
    }

    /**
     * The shop's and the buyer's details as an invoice prints them, kept on it when it is issued
     * (issued_details) so that later changes never alter it: the shop's name and phone, and for a tax
     * invoice its registered name, TIN and address; the buyer's name, address and registration number.
     *
     * @return array{shop: array{name: string, phone: ?string, address: ?string, tin: ?string}, buyer: ?array{name: string, address: ?string, number: ?string}}
     */
    public static function detailsFor(\App\Models\User $shop, ?Party $buyer, bool $taxInvoice): array
    {
        $tax = $taxInvoice ? \App\Models\ShopTaxProfile::forUser((int) $shop->getKey()) : null;

        return [
            'shop' => ['name' => (string) ($tax?->registered_name ?: $shop->shopName()), 'phone' => $shop->phone ?: null, 'address' => $tax?->business_address ?: null, 'tin' => $tax?->tin ?: null],
            'buyer' => $buyer === null ? null : ['name' => (string) $buyer->name, 'address' => $buyer->address ?: null, 'number' => $buyer->id_number ?: null],
        ];
    }

    /**
     * The details to print: as kept when it was issued, or (issued before they were kept) as they are now.
     *
     * @return array{shop: array{name: string, phone: ?string, address: ?string, tin: ?string}, buyer: ?array{name: string, address: ?string, number: ?string}}
     */
    public function details(\App\Models\User $shop): array
    {
        $kept = is_array($this->issued_details) ? $this->issued_details : [];
        if (! is_array($kept['shop'] ?? null)) {
            return self::detailsFor($shop, $this->party, $this->tax_sequence !== null);
        }
        $text = fn (mixed $value): ?string => is_scalar($value) && (string) $value !== '' ? (string) $value : null;
        $buyer = is_array($kept['buyer'] ?? null) ? $kept['buyer'] : null;

        return [
            'shop' => ['name' => (string) $text($kept['shop']['name'] ?? null), 'phone' => $text($kept['shop']['phone'] ?? null), 'address' => $text($kept['shop']['address'] ?? null), 'tin' => $text($kept['shop']['tin'] ?? null)],
            'buyer' => $buyer === null ? null : ['name' => (string) $text($buyer['name'] ?? null), 'address' => $text($buyer['address'] ?? null), 'number' => $text($buyer['number'] ?? null)],
        ];
    }
}
