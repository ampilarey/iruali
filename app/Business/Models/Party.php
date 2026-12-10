<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person or business the shop deals with: a supplier, a customer, a worker, or several of these
 * (docs/BUSINESS_TOOLS_BUILD.md, part 2). What they owe the shop, or the shop owes them, comes from
 * the books (Books::partyBalance()).
 */
class Party extends BusinessModel
{
    /** system_key of "iruali (online sales)", who owes the shop for its online sales until the payout (part 10) */
    public const ONLINE_SALES = 'iruali';

    protected $table = 'biz_parties';

    protected $fillable = ['name', 'phone', 'address', 'id_number', 'notes', 'is_supplier', 'is_customer', 'is_worker', 'terms_days', 'credit_limit', 'archived'];

    protected $casts = [
        'is_supplier' => 'boolean',
        'is_customer' => 'boolean',
        'is_worker' => 'boolean',
        'archived' => 'boolean',
        'terms_days' => 'integer',
        'credit_limit' => 'decimal:2',
        'reminded_at' => 'datetime',
        'account_version' => 'integer',
        'account_changed_at' => 'datetime',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\User, $this> the person's own iruali account, when linked */
    public function account(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    /** @return HasMany<EntryLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EntryLine::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('archived', false);
    }

    /**
     * People the shop picks for its own invoices, bills and payments: everyone but "iruali (online
     * sales)", whose sales follow the marketplace and whose payouts clear what it owes.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePickable(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('system_key')->orWhere('system_key', '!=', self::ONLINE_SALES));
    }

    /** "iruali (online sales)": nothing is entered for it by hand. */
    public function isOnlineSales(): bool
    {
        return $this->system_key === self::ONLINE_SALES;
    }

    /** "Supplier, customer" */
    public function roles(): string
    {
        return collect(['is_supplier' => __('Supplier'), 'is_customer' => __('Customer'), 'is_worker' => __('Worker')])
            ->filter(fn ($label, $flag) => (bool) $this->getAttribute($flag))->implode(', ');
    }
}
