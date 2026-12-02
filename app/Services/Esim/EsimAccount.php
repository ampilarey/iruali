<?php

namespace App\Services\Esim;

use App\Models\EsimOrder;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Sms\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * An account for someone who bought a travel eSIM without signing in, made once the eSIM is paid for:
 * the name, mobile and email typed at checkout, none of them proven and no password. Nobody is signed
 * in by this. Its owner gets in by proving the email (a code sent to it) or, where the email was
 * mistyped, by proving the mobile, which brings the eSIM to the account that proved it.
 *
 * Nothing is made when the email or the mobile already belongs to an account: the buyer is probably
 * that customer, not signed in, and the eSIM joins the account when they sign in (User::attachGuestOrders()).
 */
class EsimAccount
{
    public function forPaidOrder(Order $order): ?User
    {
        $email = mb_strtolower(trim((string) $order->guest_email));
        if ($order->user_id !== null || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $phone = PhoneNumber::normalize($order->shipping_phone);
        if (User::withTrashed()->where('email', $email)->exists() || ($phone && $this->phoneTaken($phone))) {
            return null;
        }

        return DB::transaction(function () use ($order, $email, $phone) {
            do {
                $code = strtoupper(Str::random(8));
            } while (User::where('referral_code', $code)->exists());

            $user = new User(['name' => mb_substr(trim((string) $order->guest_name), 0, 120), 'phone' => $phone]);
            $user->forceFill([
                'email' => $email, 'email_verified_at' => null, 'phone_verified_at' => null,
                'referral_code' => $code, 'preferred_language' => app()->getLocale(),
                'password' => Hash::make(Str::random(40)), 'has_password' => false, 'is_active' => true,
                'provisional_at' => now(),
            ])->save();
            $user->roles()->attach(Role::firstOrCreate(['name' => 'customer'], ['display_name' => 'Customer'])->id);

            Order::whereKey($order->id)->whereNull('user_id')->update(['user_id' => $user->id]);
            EsimOrder::where('order_id', $order->id)->whereNull('user_id')->update(['user_id' => $user->id]);
            $order->setAttribute('user_id', $user->id);
            $order->unsetRelation('user');

            return $user;
        });
    }

    protected function phoneTaken(string $phone): bool
    {
        return User::withTrashed()->whereNotNull('phone')
            ->whereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') LIKE ?", ['%'.substr($phone, -7)])
            ->get(['id', 'phone'])->contains(fn (User $u) => PhoneNumber::normalize($u->phone) === $phone);
    }
}
