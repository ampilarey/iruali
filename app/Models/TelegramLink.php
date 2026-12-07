<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Telegram chat connected to iruali (docs/TELEGRAM_PLAN.md): a customer's own chat, or for a shop
 * its owner's chat, its group, or one of its staff. Created only by TelegramInbox from a one-time code.
 */
class TelegramLink extends Model
{
    public const CUSTOMER = 'customer';

    public const SHOP_OWNER = 'shop_owner';

    public const SHOP_GROUP = 'shop_group';

    public const SHOP_STAFF = 'shop_staff';

    /** One of iruali's own staff: the team alerts their role gets (Admin → My alerts) */
    public const TEAM = 'team';

    public const SHOP_SCOPES = [self::SHOP_OWNER, self::SHOP_GROUP, self::SHOP_STAFF];

    protected $fillable = ['events'];

    protected $casts = ['events' => 'array', 'active' => 'boolean', 'last_delivered_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shop_id');
    }

    /**
     * @param  Builder<TelegramLink>  $query
     * @return Builder<TelegramLink>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * The events this chat may be told about: every customer event, or for a shop what its scope
     * (and a staff member's role) allows. Event key => label.
     *
     * @return array<string, string>
     */
    public function allowedEvents(): array
    {
        if ($this->scope === self::CUSTOMER) {
            return ['order_updates' => 'Order updates', 'delivery_updates' => 'Delivery updates', 'wishlist' => 'Wishlist price drops and back in stock'];
        }
        if ($this->scope === self::TEAM) {
            return self::teamEventsFor($this->user);
        }
        $role = $this->scope === self::SHOP_STAFF ? $this->staffRole() : null;

        return collect((array) config('telegram.shop_events'))
            ->filter(function (array $event) use ($role) {
                if ($this->scope === self::SHOP_OWNER) {
                    return true;
                }
                if (! empty($event['owner_only'])) {
                    return false;
                }

                return $this->scope === self::SHOP_GROUP || in_array($role, (array) ($event['roles'] ?? []), true);
            })
            ->map(fn (array $event) => (string) $event['label'])->all();
    }

    /**
     * The team alerts a staff member may get on Telegram, by their staff roles (config/telegram.php).
     * Nothing for someone who is not staff (any more).
     *
     * @return array<string, string>
     */
    public static function teamEventsFor(?User $user): array
    {
        if (! $user) {
            return [];
        }
        $roles = \App\Support\StaffAccess::staffRoles($user);
        $all = collect(\App\Support\TeamAlerts::EVENTS)->map(fn (array $event) => $event[0]);
        if (in_array('admin', $roles, true)) {
            return $all->all();
        }
        $allowed = collect($roles)->flatMap(fn (string $role) => (array) config('telegram.team_events.'.$role, []))->unique();

        return $all->only($allowed->all())->all();
    }

    /** Allowed, and not switched off for this chat. */
    public function wants(string $event): bool
    {
        if (! array_key_exists($event, $this->allowedEvents())) {
            return false;
        }

        return $this->events === null || in_array($event, (array) $this->events, true);
    }

    /** The staff member's role in the shop today; null once they were removed from it. */
    public function staffRole(): ?string
    {
        $role = ShopStaff::where('shop_id', $this->shop_id)->where('user_id', $this->user_id)->value('role');

        return $role === null ? null : (string) $role;
    }

    public function scopeLabel(): string
    {
        return match ($this->scope) {
            self::SHOP_OWNER => 'Owner',
            self::SHOP_GROUP => 'Group',
            self::SHOP_STAFF => 'Staff',
            self::TEAM => 'iruali team',
            default => 'Customer',
        };
    }

    public function stop(string $reason): void
    {
        $this->forceFill(['active' => false, 'stopped_reason' => $reason])->save();
    }
}
