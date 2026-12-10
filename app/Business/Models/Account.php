<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One account in a shop's books (docs/BUSINESS_TOOLS_BUILD.md → "The accounts each shop starts with").
 * The starting accounts carry a fixed key (cash, receivable, payable...); a shop adds money accounts
 * (another bank account, a cash box) and expense categories of its own, without a key.
 */
class Account extends BusinessModel
{
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    /**
     * Expense accounts the books fill by themselves: cost of goods sold (a sale), stock gain or loss
     * (counts, waste, voids) and crew and worker shares (a settled trip). Never picked for an expense.
     */
    public const AUTOMATIC_EXPENSES = ['cogs', 'stock_change', 'shares'];

    protected $table = 'biz_accounts';

    protected $fillable = ['key', 'name', 'type', 'is_money', 'archived', 'sort'];

    protected $casts = ['is_money' => 'boolean', 'archived' => 'boolean', 'sort' => 'integer'];

    /** @return HasMany<EntryLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EntryLine::class);
    }

    /**
     * What money can be spent on (Money → Expenses, a trip's expenses, Telegram): every current expense
     * category, the shop's own included, but not one the books fill by themselves.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSpendable(Builder $query): Builder
    {
        // The shop's own categories have no key: NOT IN alone would leave them out
        return $query->where('type', 'expense')->where('archived', false)
            ->where(fn (Builder $q) => $q->whereNull('key')->orWhereNotIn('key', self::AUTOMATIC_EXPENSES));
    }

    /** The name in the reader's language: the starting accounts are translated, the shop's own are as typed. */
    public function label(): string
    {
        return $this->key !== null ? __($this->name) : $this->name;
    }

    /** Assets and expenses grow with debits; the others with credits. */
    public function debitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }
}
