<?php

namespace App\Models;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements HasLocalePreference
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * A changed mobile number is not confirmed until a code proves it again: sign-in by text
     * trusts the confirmed holder of a number (findByVerifiedPhone()). The same number typed
     * another way ("+960 777 1234" for "7771234") keeps its confirmation, and a save that sets
     * phone_verified_at itself (a code was just checked) is left as it is.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user) {
            if (! $user->exists || ! $user->isDirty('phone') || $user->isDirty('phone_verified_at')) {
                return;
            }
            $before = $user->getOriginal('phone');
            $after = $user->phone;
            $same = ($a = \App\Services\Sms\PhoneNumber::normalize($before)) !== null
                ? $a === \App\Services\Sms\PhoneNumber::normalize($after)
                : (string) $before === (string) $after;
            if (! $same) {
                $user->phone_verified_at = null;
            }
        });
    }

    /**
     * Signs in with its mobile number only (no email): that number can't be changed or removed
     * by the customer, or they could no longer sign in.
     */
    public function signsInWithPhoneOnly(): bool
    {
        return blank($this->email) && $this->isPhoneVerified();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'address',
        'city',
        'state',
        'country',
        'postal_code',
        'date_of_birth',
        'gender',
        'profile_picture',
        'business_name',
        'business_description',
        'seller_applied_at',
        'payout_bank_name',
        'payout_account_name',
        'payout_account_number',
        'preferred_language',
        'shop_logo', 'shop_banner', 'delivery_notes', 'ships_to_islands', 'onboarding_completed_at',
        'notification_preferences',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'provisional_at' => 'datetime',
        'seller_approved_at' => 'datetime',
        'commission_rate' => 'decimal:2',
        'seller_applied_at' => 'datetime',
        'last_login_at' => 'datetime',
        'banned_until' => 'datetime',
        'is_seller' => 'boolean',
        'seller_approved' => 'boolean',
        'two_factor_enabled' => 'boolean',
        'referral_rewarded_at' => 'datetime',
        'marketing_opt_out_at' => 'datetime',
        'points_expiry_reminded_at' => 'datetime',
        'is_active' => 'boolean',
        'loyalty_points' => 'integer',
        'referred_by' => 'integer',
        'ships_to_islands' => 'boolean',
        'onboarding_completed_at' => 'datetime',
        'notification_preferences' => 'array',
        'team_alerts' => 'array',
        'birth_date' => 'date',
        'staff_tags' => 'array',
        'erased_at' => 'datetime',
        'wallet_balance' => 'decimal:2',
        'is_smoke_test' => 'boolean',
        'holiday_mode' => 'boolean',
        'holiday_until' => 'date',
        'holiday_started_at' => 'datetime',
        'auto_approve_listings' => 'boolean',
        'auto_approve_listings_at' => 'datetime',
        'preorders_allowed' => 'boolean',
        // The listing helper (docs/AI_LISTING_BUILD.md, Part 5): allowed by an admin, never mass-assignable
        'ai_listings_allowed' => 'boolean',
        'ai_listings_allowed_at' => 'datetime',
        'ai_listing_free_left' => 'integer',
        'ai_listings_requested_at' => 'datetime',
        'ai_listings_agreed_at' => 'datetime',
        // The listing helper's settings for this shop; null follows the common setting (AiSettings::...For())
        'ai_fee_mvr' => 'float',
        'ai_daily_limit' => 'integer',
        'ai_monthly_listings' => 'integer',
        'ai_unpaid_limit_mvr' => 'float',
        'ai_photos_per_listing' => 'integer',
        'ai_web_lookup' => 'boolean',
        'preorders_allowed_at' => 'datetime',
        'coming_soon_allowed' => 'boolean',
        'coming_soon_allowed_at' => 'datetime',
        'seller_terms_agreed_at' => 'datetime',
        'messaging_blocked_at' => 'datetime',
        'delivers_to_home_atoll' => 'boolean',
    ];

    /** Where a shop delivers (App\Services\ShopCoverage): every island, by boat, ferry or cargo. */
    public const COVERAGE_ALL = 'all';

    /** Its home island and Greater Malé (an island shop sending to Malé), plus any extra islands. */
    public const COVERAGE_HOME_AND_MALE = 'home_and_male';

    /** Its home island only, plus any extra islands. */
    public const COVERAGE_HOME_ONLY = 'home_only';

    public const COVERAGES = [self::COVERAGE_ALL, self::COVERAGE_HOME_AND_MALE, self::COVERAGE_HOME_ONLY];

    /**
     * Get the roles that belong to the user.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    /**
     * Get the user's cart.
     *
     * @return HasOne<Cart, $this>
     */
    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    /**
     * Get the user's wishlist.
     *
     * @return HasOne<Wishlist, $this>
     */
    public function wishlist(): HasOne
    {
        return $this->hasOne(Wishlist::class);
    }

    /**
     * Get the user's orders.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the user's products (if seller).
     *
     * @return HasMany<SellerOrder, $this>
     */
    public function sellerOrders(): HasMany
    {
        return $this->hasMany(SellerOrder::class, 'seller_id');
    }

    /** @return HasMany<SellerPayout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(SellerPayout::class, 'seller_id');
    }

    /**
     * Commission iruali keeps from this shop's item sales, in percent.
     */
    public function effectiveCommissionRate(): float
    {
        // iruali's own shop pays itself no commission (OwnShop)
        if (\App\Support\OwnShop::is($this)) {
            return 0.0;
        }

        return (float) ($this->commission_rate ?? Setting::get('default_commission_rate'));
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'seller_id');
    }

    /**
     * Get the user's reviews.
     *
     * @return HasMany<ProductReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    /**
     * Get all carts for the user.
     *
     * @return HasMany<Cart, $this>
     */
    public function carts(): HasMany
    {
        return $this->hasMany(Cart::class);
    }

    /**
     * Check if user has a specific role.
     */
    public function hasRole(string $role): bool
    {
        // Loaded once per request instead of a query per call (layouts ask several times per page)
        if (! $this->relationLoaded('roles')) {
            $this->load('roles');
        }

        return $this->roles->contains('name', $role);
    }

    /**
     * Check if user has any of the given roles.
     */
    public function hasAnyRole(array $roles): bool
    {
        return $this->roles()->whereIn('name', $roles)->exists();
    }

    /**
     * Check if user has all of the given roles.
     */
    public function hasAllRoles(array $roles): bool
    {
        return $this->roles()->whereIn('name', $roles)->count() === count($roles);
    }

    /**
     * Check if user is a seller.
     */
    public function isSeller(): bool
    {
        return $this->is_seller && $this->seller_approved && $this->status !== 'suspended';
    }

    /**
     * Check if user is an admin.
     */
    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    /**
     * May this account sell (open a shop, run it in the Seller Centre)? iruali's team (support,
     * finance, catalogue) runs the website and never sells; an admin account may also be iruali's
     * own shop, so the owner signs in once and switches between Admin and the Seller Centre.
     */
    public function maySell(): bool
    {
        return ! $this->isStaff() || $this->isAdmin();
    }

    /**
     * Check if user is banned.
     */
    public function isBanned(): bool
    {
        return $this->banned_until && $this->banned_until->isFuture();
    }

    /**
     * Check if user is active.
     */
    public function isActive(): bool
    {
        return $this->is_active && ! $this->isBanned();
    }

    /**
     * Check if email is verified.
     */
    public function isEmailVerified(): bool
    {
        return ! is_null($this->email_verified_at);
    }

    /**
     * Check if phone is verified.
     */
    /**
     * The account with this verified mobile number (any way it was typed), or null.
     */
    public static function findByVerifiedPhone(?string $phone): ?self
    {
        $normalized = \App\Services\Sms\PhoneNumber::normalize($phone);
        if (! $normalized) {
            return null;
        }

        return self::whereNotNull('phone_verified_at')
            ->whereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') LIKE ?", ['%'.substr($normalized, -7)])
            ->get()
            ->first(fn (self $user) => \App\Services\Sms\PhoneNumber::normalize($user->phone) === $normalized);
    }

    public function isPhoneVerified(): bool
    {
        return ! is_null($this->phone_verified_at);
    }

    /**
     * Check if 2FA is enabled.
     */
    public function isTwoFactorEnabled(): bool
    {
        return $this->two_factor_enabled && ! empty($this->two_factor_secret);
    }

    /**
     * Enable 2FA for user.
     */
    public function enableTwoFactor(): void
    {
        $this->forceFill([
            'two_factor_enabled' => true,
            'two_factor_secret' => encrypt(random_bytes(32)),
            'two_factor_recovery_codes' => encrypt(json_encode($this->generateRecoveryCodes())),
        ])->save();
    }

    /**
     * Disable 2FA for user.
     */
    public function disableTwoFactor(): void
    {
        $this->forceFill([
            'two_factor_enabled' => false,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
        ])->save();
    }

    /**
     * Generate recovery codes for 2FA.
     */
    /**
     * Eight one-time recovery codes. The plain codes are shown to the user once; only hashes are stored.
     *
     * @return string[]
     */
    public function generateRecoveryCodes(): array
    {
        return collect(range(1, 8))->map(fn () => strtoupper(Str::random(5).'-'.Str::random(5)))->all();
    }

    public function setRecoveryCodes(array $plainCodes): void
    {
        $this->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(array_map(fn ($c) => Hash::make($c), $plainCodes)))])->save();
    }

    /**
     * Use up a recovery code. Codes saved before hashing was introduced still match as plain text.
     */
    public function useRecoveryCode(string $code): bool
    {
        $stored = $this->getRecoveryCodes();
        foreach ($stored as $i => $hash) {
            if ((str_starts_with($hash, '$2y$') && Hash::check($code, $hash)) || hash_equals($hash, $code)) {
                unset($stored[$i]);
                $this->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(array_values($stored)))])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * Get recovery codes.
     */
    public function getRecoveryCodes(): array
    {
        if (! $this->two_factor_recovery_codes) {
            return [];
        }

        return json_decode(decrypt($this->two_factor_recovery_codes), true);
    }

    /**
     * Update login tracking.
     */
    public function updateLoginTracking(string $ip): void
    {
        $this->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
            'login_count' => $this->login_count + 1,
        ])->save();
    }

    /**
     * Ban user.
     */
    public function ban(string $reason, ?\DateTime $until = null): void
    {
        $this->forceFill([
            'banned_until' => $until ?? now()->addYear(),
            'banned_reason' => $reason,
        ])->save();
    }

    /**
     * Unban user.
     */
    public function unban(): void
    {
        $this->forceFill([
            'banned_until' => null,
            'banned_reason' => null,
        ])->save();
    }

    /** @return BelongsTo<User, $this> */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    /** @return HasMany<User, $this> */
    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by');
    }

    /**
     * Scope to include only soft deleted users
     */
    public function scopeOnlyTrashed($query)
    {
        return $query->onlyTrashed();
    }

    /**
     * Scope to include both active and soft deleted users
     */
    public function scopeWithTrashed($query)
    {
        return $query->withTrashed();
    }

    /**
     * Check if user is soft deleted
     */
    public function isTrashed(): bool
    {
        return $this->trashed();
    }

    /**
     * Restore a soft deleted user
     */
    public function restoreUser(): bool
    {
        return $this->restore();
    }

    /**
     * Emails go out in the user's chosen language (en or dv), English while Dhivehi is switched off.
     */
    public function preferredLocale(): ?string
    {
        return in_array($this->preferred_language, ['en', 'dv'], true) ? \App\Services\LocalizationService::usable($this->preferred_language) : null;
    }

    /**
     * Staff can open the admin area: admin, support or finance (config/staff.php says which pages).
     */
    public function isStaff(): bool
    {
        return \App\Support\StaffAccess::staffRoles($this) !== [];
    }

    /** @return HasMany<AuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /**
     * Kinds of notification a customer can route to email, SMS or both
     * (stored in notification_preferences.customer.*).
     */
    public const NOTIFICATION_TYPES = ['order_updates', 'delivery_updates', 'marketing', 'security'];

    /**
     * 'email', 'sms' or 'both' for one kind of notification. SMS needs a verified phone,
     * so an SMS choice falls back to email until the number is verified.
     */
    public function notificationPreference(string $type): string
    {
        // No email (signed up with a mobile number): messages come by SMS. Offers stay opt-in.
        $default = $type !== 'marketing' && blank($this->email) && $this->isPhoneVerified() ? 'sms' : 'email';
        $value = data_get($this->notification_preferences, 'customer.'.$type, $default);
        if (! in_array($value, ['email', 'sms', 'both'], true)) {
            $value = $default;
        }
        if ($value === 'email' && $default === 'sms') {
            return 'sms';
        }

        return $value !== 'email' && ! $this->isPhoneVerified() ? 'email' : $value;
    }

    /**
     * Notification channels for one kind of notification, from the customer's preference.
     */
    public function notificationChannels(string $type): array
    {
        return match ($this->notificationPreference($type)) {
            'sms' => ['sms'],
            'both' => ['mail', 'sms'],
            default => ['mail'],
        };
    }

    public function routeNotificationForSms(): ?string
    {
        return $this->phone;
    }

    /**
     * The bank account iruali pays this shop's earnings to (Seller Centre → Settings → Bank).
     *
     * @return HasOne<SellerBankAccount, $this>
     */
    public function bankAccount(): HasOne
    {
        return $this->hasOne(SellerBankAccount::class);
    }

    public function shopName(): string
    {
        return $this->business_name ?: $this->name;
    }

    /**
     * Has the shop finished its onboarding checklist (logo, banner, about, phone, delivery, bank, a product)?
     */
    public function isOnboarded(): bool
    {
        return $this->onboarding_completed_at !== null;
    }

    /**
     * The shop emails this user can turn off, all on unless saved otherwise.
     */
    public const SELLER_NOTIFICATION_TYPES = ['new_order', 'return', 'payout', 'low_stock', 'quotes'];

    /**
     * @return array<string, bool>
     */
    public function notificationPreferences(): array
    {
        $saved = is_array($this->notification_preferences) ? $this->notification_preferences : [];

        return collect(self::SELLER_NOTIFICATION_TYPES)->mapWithKeys(fn ($type) => [$type => (bool) ($saved[$type] ?? true)])->all();
    }

    public function wantsNotification(string $type): bool
    {
        return $this->notificationPreferences()[$type] ?? true;
    }

    /**
     * Saved delivery addresses (My Account → Addresses).
     *
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function defaultAddress(): ?Address
    {
        return $this->addresses()->where('is_default', true)->first() ?? $this->addresses()->orderBy('id')->first();
    }

    /**
     * Browsers that asked for push notifications about this user's orders.
     *
     * @return HasMany<PushSubscription, $this>
     */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    /**
     * Every loyalty-point movement; loyalty_points is their running sum.
     *
     * @return HasMany<PointsTransaction, $this>
     */
    public function pointsTransactions(): HasMany
    {
        return $this->hasMany(PointsTransaction::class);
    }

    /**
     * Store credit movements; wallet_balance is their running sum.
     *
     * @return HasMany<WalletTransaction, $this>
     */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /** @return HasMany<GiftCard, $this> */
    public function giftCardsBought(): HasMany
    {
        return $this->hasMany(GiftCard::class, 'purchaser_id');
    }

    /**
     * The post-deploy smoke test's customer (php artisan iruali:smoke): no emails, rewards or analytics.
     */
    public function isSmokeTest(): bool
    {
        return (bool) $this->is_smoke_test;
    }

    public function scopeWithoutSmokeTests($query)
    {
        return $query->where('users.is_smoke_test', false);
    }

    /**
     * Brands this customer follows (Follow on a brand page; My Account → Brands you follow).
     *
     * @return BelongsToMany<Brand, $this>
     */
    public function followedBrands(): BelongsToMany
    {
        return $this->belongsToMany(Brand::class, 'brand_follows')->withPivot('notified_at')->withTimestamps();
    }

    /**
     * Customer emails that are email-or-nothing rather than email, SMS or both. They are stored
     * with the others in notification_preferences.customer.*: 'email' (the default) or 'off'.
     */
    public const OPTIONAL_EMAIL_TYPES = ['brand_updates', 'wishlist_price_drops'];

    /** 'email' or 'off' for one of OPTIONAL_EMAIL_TYPES. */
    public function emailPreference(string $type): string
    {
        return data_get($this->notification_preferences, 'customer.'.$type) === 'off' ? 'off' : 'email';
    }

    /**
     * The daily email about brands this customer follows: on unless they switched it off, or
     * switched off marketing emails altogether (they were told they would only get order emails).
     */
    public function wantsBrandUpdates(): bool
    {
        return $this->emailPreference('brand_updates') === 'email' && $this->marketing_opt_out_at === null
            && filled($this->email) && $this->isActive() && ! $this->isSmokeTest();
    }

    /**
     * The shop's business verification (registration certificate and the owner's ID card), checked
     * by iruali in Admin → Verifications.
     *
     * @return HasOne<SellerVerification, $this>
     */
    public function businessVerification(): HasOne
    {
        return $this->hasOne(SellerVerification::class);
    }

    /**
     * Every version of the Seller Terms this shop agreed to (App\Support\SellerTerms).
     *
     * @return HasMany<SellerTermsAgreement, $this>
     */
    public function sellerTermsAgreements(): HasMany
    {
        return $this->hasMany(SellerTermsAgreement::class);
    }

    /** iruali has checked this shop's business registration: it shows "Verified business". */
    public function hasVerifiedBusiness(): bool
    {
        return $this->businessVerification?->status === SellerVerification::APPROVED;
    }

    /**
     * Trusted shop: its new listings and edits go live without an admin's review. Off for every shop
     * until an admin turns it on (Admin → Sellers → the shop's page; auto_approve_listings is not
     * mass-assignable), and it only counts while the shop is an approved, non-suspended seller.
     * It belongs to the owner's account: shop staff act for the shop (CurrentShop).
     */
    public function autoApprovesListings(): bool
    {
        return (bool) $this->auto_approve_listings && $this->isSeller();
    }

    /**
     * Pre-orders (the product form's "Pre-order" fieldset, Seller Centre → Pre-orders, PreorderService):
     * off for every shop until an admin allows them (Admin → Sellers → the shop's page;
     * preorders_allowed is not mass-assignable), and only while the shop is an approved, non-suspended
     * seller. A shop that is not allowed sees nothing of them and takes no new pre-orders.
     */
    public function allowsPreorders(): bool
    {
        return (bool) $this->preorders_allowed && $this->isSeller();
    }

    /**
     * "Coming soon" (the product form's fieldset, ComingSoonService): allowed by an admin like
     * pre-orders, separately (coming_soon_allowed, not mass-assignable).
     */
    public function allowsComingSoon(): bool
    {
        return (bool) $this->coming_soon_allowed && $this->isSeller();
    }

    /**
     * Holiday mode (Seller Centre → Settings → Holiday mode): the shop's products stay listed but
     * nobody can order them. It ends by itself on the back-on date (holiday_until is the first day
     * the shop takes orders again; a date check, no scheduled job) or when the shop switches it off.
     */
    public function isOnHoliday(): bool
    {
        return (bool) $this->holiday_mode && ($this->holiday_until === null || today()->lt($this->holiday_until));
    }

    /**
     * The daily price-drop alert for wishlisted products (wishlist:price-drops), by email and, on
     * devices that allowed it, push: on unless switched off here or with marketing emails.
     */
    public function wantsWishlistPriceDrops(): bool
    {
        return $this->emailPreference('wishlist_price_drops') === 'email' && $this->marketing_opt_out_at === null
            && filled($this->email) && $this->isActive() && ! $this->isSmokeTest();
    }

    /**
     * Google, Facebook and Apple accounts this customer signs in with (My Account → Security).
     *
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Does the customer have a password of their own? Accounts made by a Google, Facebook or Apple
     * sign-in do not until they set one (by the emailed link), so they cannot unlink their last one.
     */
    public function hasPassword(): bool
    {
        return (bool) ($this->getAttribute('has_password') ?? true);
    }

    /**
     * The shop's home island (Seller Centre → Profile). home_island_id, delivery_coverage,
     * delivers_to_home_atoll and shopping_island_id are not mass-assignable: they are saved with
     * forceFill() from validated input (ShopCoverage::save(), ShoppingIsland).
     *
     * @return BelongsTo<Island, $this>
     */
    public function homeIsland(): BelongsTo
    {
        return $this->belongsTo(Island::class, 'home_island_id');
    }

    /**
     * Extra islands a shop that does not deliver everywhere also reaches (ferry-connected neighbours).
     *
     * @return BelongsToMany<Island, $this>
     */
    public function deliveryIslands(): BelongsToMany
    {
        return $this->belongsToMany(Island::class, 'shop_delivery_islands', 'seller_id', 'island_id')->withTimestamps();
    }

    /**
     * The island a signed-in customer shops for ("Delivering to"), kept across devices.
     *
     * @return BelongsTo<Island, $this>
     */
    public function shoppingIsland(): BelongsTo
    {
        return $this->belongsTo(Island::class, 'shopping_island_id');
    }

    public function deliveryCoverage(): string
    {
        return in_array($this->delivery_coverage, self::COVERAGES, true) ? $this->delivery_coverage : self::COVERAGE_ALL;
    }

    /**
     * End every other sign-in: other browsers' sessions (except $keepSessionId), remember-me cookies and app
     * tokens. After a password change or reset, and when an account is claimed by proving its email.
     */
    public function endOtherSessions(?string $keepSessionId = null): void
    {
        if (config('session.driver') === 'database') {
            \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))->where('user_id', $this->id)
                ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))->delete();
        }
        $this->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();
        $this->tokens()->delete();
    }

    /**
     * Orders placed as a guest come to the account: those with its email, once the email is proven, and travel
     * eSIMs bought with its mobile number, once the number is proven (an eSIM has no delivery, so the mobile
     * typed at checkout is the buyer's own; on an ordinary order it may be whoever receives the parcel).
     */
    public function attachGuestOrders(): void
    {
        $ids = [];
        if ($this->isEmailVerified() && filled($this->email)) {
            $ids = Order::whereNull('user_id')->where('guest_email', mb_strtolower((string) $this->email))->pluck('id')->all();
        }
        $phone = $this->isPhoneVerified() ? \App\Services\Sms\PhoneNumber::normalize($this->phone) : null;
        if ($phone) {
            $byPhone = Order::whereNull('user_id')->whereHas('esim')
                ->whereRaw("REPLACE(REPLACE(REPLACE(shipping_phone, ' ', ''), '-', ''), '+', '') LIKE ?", ['%'.substr($phone, -7)])
                ->get(['id', 'shipping_phone'])
                ->filter(fn (Order $order) => \App\Services\Sms\PhoneNumber::normalize($order->shipping_phone) === $phone);
            $ids = array_merge($ids, $byPhone->pluck('id')->all());
            $this->takeOverProvisionalEsims($phone);
        }
        if ($ids !== []) {
            Order::whereIn('id', $ids)->whereNull('user_id')->update(['user_id' => $this->id]);
            EsimOrder::whereIn('order_id', $ids)->whereNull('user_id')->update(['user_id' => $this->id]);
        }
        // An account opened with just an SMS code has no name or email: what they typed when buying an eSIM fills the gaps
        if (blank($this->name) || blank($this->email)) {
            $typed = Order::where('user_id', $this->id)->whereHas('esim')->whereNotNull('guest_email')->latest('id')->first(['id', 'guest_name', 'guest_email']);
            if ($typed) {
                $this->fillMissingContact($typed->guest_name, $typed->guest_email);
            }
        }
    }

    /**
     * This account has just proven a mobile number that eSIMs were bought with by someone who never signed in to
     * the account made for them (an email mistyped at checkout is the usual reason: its code can never be read).
     * Those eSIMs come here, and the empty account is closed.
     */
    protected function takeOverProvisionalEsims(string $phone): void
    {
        $orders = Order::whereHas('esim')->where('user_id', '!=', $this->id)
            ->whereHas('user', fn ($q) => $q->whereNotNull('provisional_at'))
            ->whereRaw("REPLACE(REPLACE(REPLACE(shipping_phone, ' ', ''), '-', ''), '+', '') LIKE ?", ['%'.substr($phone, -7)])
            ->get(['id', 'user_id', 'shipping_phone', 'guest_name'])
            ->filter(fn (Order $order) => \App\Services\Sms\PhoneNumber::normalize($order->shipping_phone) === $phone);
        if ($orders->isEmpty()) {
            return;
        }
        $from = $orders->pluck('user_id')->unique()->all();
        Order::whereIn('id', $orders->pluck('id'))->update(['user_id' => $this->id]);
        EsimOrder::whereIn('order_id', $orders->pluck('id'))->update(['user_id' => $this->id]);
        $this->fillMissingContact($orders->last()->guest_name, null);
        foreach (self::whereIn('id', $from)->whereNotNull('provisional_at')->get() as $shell) {
            if (! Order::where('user_id', $shell->id)->exists()) {
                $shell->forceFill(['email' => null, 'phone' => null])->save();
                $shell->delete();
            }
        }
    }

    /** Signed in for the first time: the account made at an eSIM purchase is an ordinary one from now on. */
    public function endProvisional(): void
    {
        if ($this->provisional_at !== null) {
            $this->forceFill(['provisional_at' => null])->save();
        }
    }

    /**
     * The name and email typed at a checkout, kept on the account where it has none. The email is not proven by
     * this (emailIsUnproven() covers that), and one that another account already has is left alone.
     */
    public function fillMissingContact(?string $name, ?string $email): void
    {
        $name = trim((string) $name);
        $email = mb_strtolower(trim((string) $email));
        $fill = [];
        if (blank($this->name) && $name !== '') {
            $fill['name'] = mb_substr($name, 0, 120);
        }
        if (blank($this->email) && filter_var($email, FILTER_VALIDATE_EMAIL) && ! self::withTrashed()->where('email', $email)->exists()) {
            $fill['email'] = $email;
            $fill['email_verified_at'] = null;
        }
        if ($fill !== []) {
            $this->forceFill($fill)->save();
        }
    }

    /**
     * Someone just proved they own this account's email (a code that reached the inbox, or Google/Facebook vouching
     * for it) while signing in. If the email was never confirmed, whoever opened the account may not have been
     * its owner: the password they chose, their two-step sign-in and their sessions are thrown away, so a pre-made
     * account can't be used to watch the real owner. Then the email counts as confirmed and its guest orders come along.
     *
     * Only for an account nobody else can get into: one with a confirmed mobile number or a linked Google/Facebook/
     * Apple sign-in belongs to whoever holds those (emailIsUnproven() and releaseUnprovenEmail() handle it).
     */
    public function claimByEmailProof(): void
    {
        if (! $this->isEmailVerified()) {
            if ($this->hasPassword()) {
                $this->forceFill(['password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(40)), 'has_password' => false]);
            }
            if (! $this->isStaff()) {
                $this->forceFill(['two_factor_enabled' => false, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null]);
            }
            $this->forceFill(['email_verified_at' => now()])->save();
            $this->endOtherSessions();
        }
        $this->attachGuestOrders();
    }

    /**
     * The account has an email nobody has confirmed, and another way in (a confirmed mobile number or a linked
     * social sign-in). Whoever proves the email may be someone else entirely: an email typed onto an account is
     * no proof of who owns the account. They must not be handed it.
     */
    /**
     * The password reset link. Not to an email nobody proved on an account that is someone's by its
     * phone or social sign-in (emailIsUnproven()): the link would let whoever holds the email set a
     * password and walk in. The owner, signed in, can still ask for it (a first password from My Account).
     */
    public function sendPasswordResetNotification($token): void
    {
        if ($this->emailIsUnproven() && \Illuminate\Support\Facades\Auth::id() !== $this->id) {
            return;
        }
        $this->notify(new \Illuminate\Auth\Notifications\ResetPassword($token));
    }

    public function emailIsUnproven(): bool
    {
        return filled($this->email) && ! $this->isEmailVerified()
            && ($this->isPhoneVerified() || \App\Models\SocialAccount::where('user_id', $this->id)->exists());
    }

    /**
     * The real owner of the email just proved it, and the account is someone else's (emailIsUnproven()): the email
     * comes off that account, so its owner can open their own. The account keeps its other ways in.
     */
    public function releaseUnprovenEmail(): void
    {
        \App\Support\Audit::record('account.email_released', $this, ['email' => $this->email]);
        $this->forceFill(['email' => null, 'email_verified_at' => null])->save();
    }
}
