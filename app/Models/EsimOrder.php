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

    /** A top-up: data added to an eSIM bought earlier (parent) */
    public const TOPUP = 'topup';

    protected $casts = [
        'activation_code' => 'encrypted', 'can_top_up' => 'boolean', 'price' => 'decimal:2', 'cost' => 'decimal:2', 'usd_rate' => 'decimal:4',
        'volume' => 'integer', 'duration' => 'integer', 'data_type' => 'integer', 'active_type' => 'integer', 'cost_units' => 'integer', 'attempts' => 'integer', 'period_num' => 'integer',
        'ordered_at' => 'datetime', 'issued_at' => 'datetime', 'expires_at' => 'datetime', 'plan_expires_at' => 'datetime',
        'usage_checked_at' => 'datetime', 'low_data_notified_at' => 'datetime', 'expiry_notified_at' => 'datetime', 'cancelled_at' => 'datetime',
        'total_volume' => 'integer', 'data_used' => 'integer',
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

    /** @return BelongsTo<EsimOrder, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<EsimOrder, $this> */
    public function topUps(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** For a top-up: the order of the eSIM it was added to (where the QR code and usage are), if it is still there. */
    public function esimOrderPage(): Order
    {
        $parentOrderId = $this->parent_id ? self::whereKey($this->parent_id)->value('order_id') : null;

        return ($parentOrderId ? Order::find($parentOrderId) : null) ?? $this->order;
    }

    public function isTopUp(): bool
    {
        return $this->kind === self::TOPUP;
    }

    /** Never put on a phone and no data used: it can still be cancelled at eSIM Access for a refund. */
    public function looksUnused(): bool
    {
        return $this->isReady() && ! $this->isTopUp() && in_array($this->smdp_status, [null, 'RELEASED'], true)
            && in_array($this->esim_status, [null, 'GOT_RESOURCE'], true) && (int) $this->data_used === 0 && ! $this->topUps()->where('status', self::READY)->exists();
    }

    /** The plan is over (used up and expired, expired unused, cancelled or revoked): nothing more can be added. */
    public function isOver(): bool
    {
        return in_array($this->esim_status, ['USED_EXPIRED', 'UNUSED_EXPIRED', 'CANCEL', 'REVOKED'], true)
            || ($this->plan_expires_at !== null && $this->plan_expires_at->isPast());
    }

    public function canBeToppedUp(): bool
    {
        return $this->isReady() && ! $this->isTopUp() && $this->can_top_up && ! $this->isOver();
    }

    /** Bytes on the eSIM now (the plan, plus top-ups once eSIM Access reports them). */
    public function totalBytes(): int
    {
        return (int) ($this->total_volume ?: $this->volume);
    }

    public function remainingBytes(): int
    {
        return max(0, $this->totalBytes() - (int) $this->data_used);
    }

    public static function bytesLabel(int $bytes): string
    {
        $gb = $bytes / 1073741824;

        return $gb >= 1 ? rtrim(rtrim(number_format($gb, 2), '0'), '.').' GB' : (int) round($bytes / 1048576).' MB';
    }

    /** A plain word for where the eSIM is: not_installed, installed, in_use, used_up, expired, cancelled. */
    public function stage(): string
    {
        return match (true) {
            $this->status === self::CANCELLED || in_array($this->esim_status, ['CANCEL', 'REVOKED'], true) => 'cancelled',
            in_array($this->esim_status, ['USED_EXPIRED', 'UNUSED_EXPIRED'], true) || ($this->plan_expires_at !== null && $this->plan_expires_at->isPast()) => 'expired',
            $this->esim_status === 'USED_UP' => 'used_up',
            $this->esim_status === 'IN_USE' => 'in_use',
            in_array($this->smdp_status, ['DOWNLOAD', 'INSTALLATION', 'ENABLED', 'DISABLED', 'DELETED'], true) => 'installed',
            default => 'not_installed',
        };
    }

    public function isReady(): bool
    {
        return $this->status === self::READY && filled($this->activation_code);
    }

    /** "1 GB", "500 MB". */
    public function dataLabel(): string
    {
        $gb = $this->volume / 1073741824;
        $amount = $gb >= 1 ? rtrim(rtrim(number_format($gb, 1), '0'), '.').' GB' : (int) round($this->volume / 1048576).' MB';

        // A day pass: that much each day
        return $this->period_num ? __(':amount a day', ['amount' => $amount]) : $amount;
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

    public function flag(): string
    {
        return EsimLocation::flagFor($this->location_code);
    }

    /**
     * Links that open the phone's own "add eSIM" screen with this eSIM filled in, for someone reading the page on
     * the phone they are installing it on (a phone cannot scan its own screen). Apple's and Google's own addresses:
     * iOS 17.4 or newer, and recent Android phones; older ones use the QR code or type the codes in.
     *
     * @return array{ios: string, android: string}|null
     */
    public function installLinks(): ?array
    {
        $code = (string) $this->activation_code;
        if (! str_starts_with($code, 'LPA:')) {
            return null;
        }

        return [
            'ios' => 'https://esimsetup.apple.com/esim_qrcode_provisioning?carddata='.rawurlencode($code),
            'android' => 'https://esimsetup.android.com/esim_qrcode_provisioning?carddata='.rawurlencode($code),
        ];
    }

    /** Whole days until the plan ends (0 on its last day); null when it has not started or has ended. */
    public function daysLeft(): ?int
    {
        return $this->plan_expires_at !== null && $this->plan_expires_at->isFuture() ? (int) floor(now()->diffInHours($this->plan_expires_at) / 24) : null;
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
