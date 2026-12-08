<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A trip (or harvest, job): who took part, what it cost, what came back, and its settlement (TripService). */
class Trip extends BusinessModel
{
    protected $table = 'biz_trips';

    protected $fillable = ['asset_id', 'name', 'started_on', 'ended_on', 'owner_cut_pct', 'loss_rule', 'note', 'created_by'];

    protected $casts = [
        'started_on' => 'date', 'ended_on' => 'date', 'settled_at' => 'datetime',
        'owner_cut_pct' => 'decimal:2', 'carried_in' => 'decimal:2', 'income' => 'decimal:2', 'expenses' => 'decimal:2',
        'profit' => 'decimal:2', 'owner_cut' => 'decimal:2', 'carry_out' => 'decimal:2',
    ];

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return HasMany<TripMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(TripMember::class)->orderByRaw('party_id IS NOT NULL')->orderBy('id');
    }

    /** @return HasMany<TripOutput, $this> every line, removed ones too */
    public function outputs(): HasMany
    {
        return $this->hasMany(TripOutput::class)->orderBy('id');
    }

    /** @return HasMany<TripOutput, $this> the lines that count (TripOutput::scopeCounted) */
    public function countedOutputs(): HasMany
    {
        return $this->hasMany(TripOutput::class)->whereNull('voided_at')->whereDoesntHave('doc', fn ($doc) => $doc->where('status', 'void'))->orderBy('id');
    }

    /** @return HasMany<Expense, $this> */
    public function expenseRows(): HasMany
    {
        return $this->hasMany(Expense::class)->whereNull('voided_at')->orderBy('date')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
