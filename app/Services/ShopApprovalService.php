<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit;

/**
 * Deciding on a shop's application and on a new product, from Admin or from a Telegram button: the same
 * checks and the same audit either way. Each returns null when done, or why it could not be done.
 */
class ShopApprovalService
{
    public function approveShop(User $seller, User $admin, string $source = 'admin'): ?string
    {
        // iruali's team runs the website and never sells (an admin account may be iruali's own shop)
        if (! $seller->maySell()) {
            return 'This is an iruali team account (support, finance or catalogue), so it cannot be a shop. The shop must apply with an account of its own.';
        }
        if ($seller->is_seller && $seller->seller_approved) {
            return null;
        }
        $seller->forceFill(['status' => 'active', 'is_seller' => true, 'seller_approved' => true, 'seller_approved_at' => now()])->save();
        $this->audit('seller.approved', $seller, ['business_name' => $seller->business_name], $admin, $source);

        return null;
    }

    public function rejectShop(User $seller, User $admin, string $source = 'admin'): ?string
    {
        $sellerRole = Role::where('name', 'seller')->first();
        if ($sellerRole) {
            $seller->roles()->detach($sellerRole->id);
        }
        $seller->forceFill(['is_seller' => false, 'seller_approved' => false, 'seller_approved_at' => null])->save();
        \App\Business\Billing\BusinessAccess::shopClosed($seller); // its Business tools records stay downloadable for 90 days
        // No seller access, so nothing of theirs stays on sale (as for a suspension)
        $deactivated = Product::where('seller_id', $seller->id)->where('is_active', true)->update(['is_active' => false]);
        $this->audit('seller.rejected', $seller, ['business_name' => $seller->business_name, 'products_deactivated' => $deactivated], $admin, $source);

        return null;
    }

    public function approveProduct(Product $product, User $admin, string $source = 'admin'): ?string
    {
        // A customer's item request product is never put on sale (Admin → Item requests)
        if ($product->item_request_id !== null || $product->isSystem()) {
            return 'This product cannot be put on sale.';
        }
        if (app(OnboardingService::class)->blocksActivation($product->seller)) {
            return __('This shop has not completed its checklist yet (logo, banner, about, phone, delivery, bank account, a product), so its products cannot go live.');
        }
        $product->update(['is_active' => true, 'approved_at' => $product->approved_at ?? now()]);
        $product->forceFill(['rejected_at' => null, 'rejection_reason' => null])->save();
        $this->audit('product.approved', $product, ['name' => $product->name], $admin, $source);
        // A social post draft for the new product, waiting for approval (Admin → Social posts)
        if (filter_var(\App\Models\Setting::get('social_auto_drafts', 0), FILTER_VALIDATE_BOOL) && SocialPublisher::configuredChannels() !== []) {
            \App\Models\SocialPost::draftForProduct($product);
        }

        return null;
    }

    /**
     * A new product (never approved) is not approved: it stays out of the shop and the shop is told why. It can
     * change the product and save it, which sends it again.
     */
    public function rejectProduct(Product $product, User $admin, string $reason, string $source = 'admin'): ?string
    {
        if ($product->is_active || $product->approved_at !== null) {
            return 'This product was approved before. To take it off the shop, switch it off or suspend the shop.';
        }
        $product->forceFill(['rejected_at' => now(), 'rejection_reason' => mb_substr(trim($reason), 0, 500)])->save();
        $this->audit('product.rejected', $product, ['name' => $product->getTranslation('name', 'en', false), 'reason' => $reason], $admin, $source);
        try {
            $product->seller?->notify(new \App\Notifications\ProductNotApproved($product));
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    /** Suspend a shop: the account is marked suspended and every product of its is switched off. */
    public function suspendShop(User $seller, User $admin, string $source = 'admin'): ?string
    {
        if ($seller->status === 'suspended') {
            return $seller->shopName().' is already suspended.';
        }
        $seller->forceFill(['status' => 'suspended'])->save(); // status is deliberately not mass-assignable
        Product::where('seller_id', $seller->id)->update(['is_active' => false]);
        $this->audit('seller.suspended', $seller, ['business_name' => $seller->business_name], $admin, $source);

        return null;
    }

    /** In the audit log as the admin, also when nobody is signed in (a Telegram button). */
    protected function audit(string $action, \Illuminate\Database\Eloquent\Model $subject, array $details, User $admin, string $source): void
    {
        $entry = Audit::record($action, $subject, $source === 'admin' ? $details : $details + ['source' => $source]);
        if ($source !== 'admin') {
            $entry?->forceFill(['user_id' => $admin->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();
        }
    }
}
