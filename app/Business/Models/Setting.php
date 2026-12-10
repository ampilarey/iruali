<?php

namespace App\Business\Models;

/**
 * A shop's Business tools settings (one row): its kind of business (config('business.kinds'): the words,
 * units and examples it sees), the day its books are closed through, and stock options (part 3).
 */
class Setting extends BusinessModel
{
    protected $table = 'biz_settings';

    protected $fillable = ['kind', 'closed_through', 'allow_negative_stock', 'default_location_id', 'units', 'auto_remind', 'loss_rule'];

    protected $casts = ['closed_through' => 'date', 'allow_negative_stock' => 'boolean', 'units' => 'array', 'auto_remind' => 'boolean'];

    /** @return list<string> the shop's kind's starting units first, then the other usual units, then the shop's own */
    public function unitList(): array
    {
        return array_values(array_unique(array_merge((array) config('business.kinds.'.$this->kind.'.units', []), (array) config('business.units'), array_map('strval', (array) $this->units))));
    }

    /** The kind is picked once: it can still change until anything has been posted. */
    public function kindLocked(): bool
    {
        return $this->kind !== null && (Entry::query()->exists() || StockMove::query()->exists());
    }

    /** The current shop's settings, or null before its set-up page is done. */
    public static function current(): ?self
    {
        return self::query()->first();
    }

    /** A word for this shop's kind of business: word('trip') is "Trip", "Harvest"... */
    public function word(string $key): string
    {
        return (string) (config('business.kinds.'.$this->kind.'.words.'.$key) ?? config('business.kinds.other.words.'.$key) ?? $key);
    }
}
