<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A travel eSIM bought on iruali: the plan as bought, what it cost, and the eSIM once eSIM Access
 * has issued it (EsimProvisioner). One per order.
 */
class EsimOrder extends Model
{
    public const AWAITING_PAYMENT = 'awaiting_payment';

    public const ORDERING = 'ordering'; // paid: being bought and prepared at eSIM Access

    public const READY = 'ready';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $casts = [
        'activation_code' => 'encrypted', 'can_top_up' => 'boolean', 'price' => 'decimal:2', 'cost' => 'decimal:2', 'usd_rate' => 'decimal:4',
        'volume' => 'integer', 'duration' => 'integer', 'data_type' => 'integer', 'active_type' => 'integer', 'cost_units' => 'integer', 'attempts' => 'integer',
        'ordered_at' => 'datetime', 'issued_at' => 'datetime', 'expires_at' => 'datetime',
    ];

    protected $hidden = ['activation_code'];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isReady(): bool
    {
        return $this->status === self::READY && filled($this->activation_code);
    }

    /** "1 GB", "500 MB". */
    public function dataLabel(): string
    {
        $gb = $this->volume / 1073741824;

        return $gb >= 1 ? rtrim(rtrim(number_format($gb, 1), '0'), '.').' GB' : (int) round($this->volume / 1048576).' MB';
    }

    /**
     * The two values for typing the eSIM in by hand, from the activation code
     * ("LPA:1$smdp.address$MATCHING-ID"): [SM-DP+ address, activation code].
     *
     * @return array{0: string, 1: string}|null
     */
    public function manualCodes(): ?array
    {
        $parts = explode('$', (string) $this->activation_code);

        return count($parts) >= 3 ? [$parts[1], $parts[2]] : null;
    }

    /** The QR code as an SVG picture, drawn here (nothing is loaded from another website). */
    public function qrSvg(int $size = 240): ?string
    {
        if (! filled($this->activation_code)) {
            return null;
        }
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(new \BaconQrCode\Renderer\RendererStyle\RendererStyle($size, 2), new \BaconQrCode\Renderer\Image\SvgImageBackEnd);
        $svg = (new \BaconQrCode\Writer($renderer))->writeString((string) $this->activation_code);

        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }
}
