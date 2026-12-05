<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product a shop photographed for the listing helper (docs/AI_LISTING_BUILD.md): the photos (kept
 * privately until the product is saved), what the helper read from them, the draft for the product form,
 * and the product it became. A draft only: nothing here is public or sets a price or stock.
 *
 * @property list<string>|null $photos
 * @property array<string, mixed>|null $read
 * @property array<string, mixed>|null $found
 * @property array<string, mixed>|null $draft
 */
class AiListing extends Model
{
    public const READING = 'reading';

    public const READY = 'ready';

    public const USED = 'used';

    public const FAILED = 'failed';

    public const DISCARDED = 'discarded';

    /** Private disk the photos are kept on until the product is saved. */
    public const DISK = 'local';

    protected $fillable = ['seller_id', 'user_id', 'status', 'note', 'photos', 'read', 'found', 'draft', 'failure', 'product_id', 'source_url'];

    // fee is set only by App\Services\Ai\AiFees

    protected $casts = [
        'photos' => 'array',
        'read' => 'array',
        'found' => 'array',
        'draft' => 'array',
        'fee' => 'decimal:2',
    ];

    /** @return BelongsTo<User, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /** @return BelongsTo<User, $this> */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    /** The product's name as read, for lists and messages. */
    public function title(): string
    {
        $name = trim((string) ($this->draft['name_en'] ?? $this->read['name'] ?? ''));

        return $name !== '' ? $name : ($this->source_url ? __('Product from a link') : __('Product from photos'));
    }
}
