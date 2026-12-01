<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * Audit::record('order.status', $order, ['from' => 'pending', 'to' => 'shipped']);
 *
 * Records who (the signed-in user, if any) did what to which record. Never throws: a failed
 * audit write must not undo the action it describes.
 */
class Audit
{
    /** Actions the admin audit page offers as filters, with a label. */
    public const ACTIONS = [
        'order.status' => 'Order status changed',
        'esim.cancelled' => 'Unused eSIM cancelled and refunded',
        'settings.esim' => 'eSIM settings changed',
        'settings.own_shop' => 'iruali\'s own shop changed',
        'order.part_status' => 'Shop\'s part moved on from Telegram',
        'customer.credit' => 'Pay later account changed',
        'customer.merged' => 'Duplicate customer account merged',
        'customer.erased' => 'Customer personal data erased',
        'customer.phone_changed' => 'Customer phone changed by staff',
        'order.cancelled' => 'Order cancelled',
        'refund.flagged' => 'Refund flagged',
        'refund.recorded' => 'Refund recorded',
        'webhook.added' => 'Webhook added',
        'webhook.removed' => 'Webhook removed',
        'tax.period_locked' => 'GST month locked (return filed)',
        'tax.period_unlocked' => 'GST month unlocked',
        'settlement.imported' => 'Bank statement imported',
        'home_page.published' => 'Home page layout published',
        'social.approved' => 'Social post approved',
        'sms.campaign_sent' => 'SMS campaign sent',
        'refund.approved' => 'Refund approved (second person)',
        'payout.created' => 'Payout created / paid',
        'seller.approved' => 'Seller approved',
        'seller.rejected' => 'Seller rejected',
        'seller.suspended' => 'Seller suspended',
        'product.approved' => 'Product approved',
        'product.rejected' => 'Product rejected',
        'product.auto_approved' => 'Product published by a trusted shop (automatic approval)',
        'product.change_approved' => 'Product changes approved',
        'product.change_rejected' => 'Product changes rejected',
        'seller.auto_approve_on' => 'Shop made trusted (listings skip review)',
        'seller.auto_approve_off' => 'Shop no longer trusted (listings reviewed again)',
        'brand.updated' => 'Brand edited',
        'brand.reviewed' => 'Brand reviewed',
        'brand.merged' => 'Brands merged',
        'brand.deleted' => 'Brand deleted',
        'brand.seller_authorised' => 'Brand authorised seller added',
        'brand.seller_unauthorised' => 'Brand authorised seller removed',
        'settings.saved' => 'Settings saved',
        'legal.saved' => 'Legal page saved',
        'seller_terms.published' => 'New seller terms version published',
        'seller_terms.agreed' => 'Shop agreed to the seller terms',
        'item_request.quoted' => 'Item request priced',
        'item_request.declined' => 'Item request declined',
        'messaging.blocked' => 'Account stopped from sending messages',
        'messaging.unblocked' => 'Account may send messages again',
        'demo.removed' => 'Sample data removed',
        'demo.restored' => 'Sample data restored',
        'voucher.created' => 'Voucher created',
        'voucher.updated' => 'Voucher updated',
        'voucher.deleted' => 'Voucher deleted',
        'voucher.batch' => 'Discount card batch made',
        'user.role' => 'User role changed',
        'staff.login' => 'Staff signed in',
        'settings.ordering_pause' => 'Ordering paused or resumed',
        'staff.locked' => 'Staff account locked (wrong sign-in tries)',
        'staff.unlocked' => 'Staff account unlocked',
        'staff.two_factor_reset' => 'Staff two-step sign-in reset by an admin',
        'staff.created' => 'Staff account created',
        'account.signed_out_everywhere' => 'Signed out on every device',
        'seller.verification_submitted' => 'Business documents sent',
        'seller.verification_approved' => 'Business verified',
        'seller.verification_rejected' => 'Business verification rejected',
        'seller.holiday' => 'Shop holiday mode changed',
        'payouts.verified_business_rule' => 'Payout rule (verified business) changed',
        'delivery.saved' => 'Delivery rates and time slots saved',
        'pickup.confirmed' => 'Pickup confirmed for a shop',
        'newsletter.sent' => 'Newsletter sent',
        'quote.closed' => 'Quote request closed by staff',
        'quote.message' => 'Quote request message from staff',
        'tax.settings_saved' => 'Tax settings saved',
        'shop.tax_details_saved' => 'Shop tax details saved',
        'shop_staff.invited' => 'Shop staff invited',
        'shop_staff.invitation_revoked' => 'Shop staff invitation withdrawn',
        'shop_staff.joined' => 'Shop staff joined',
        'shop_staff.role_changed' => 'Shop staff role changed',
        'shop_staff.removed' => 'Shop staff removed',
        'shop_staff.two_factor' => 'Shop staff two-step sign-in rule changed',
        'settings.staff_two_factor' => 'Admin staff two-step sign-in rule changed',
        'sms.settings_saved' => 'SMS switches and limits changed',
        'sms.type_saved' => 'SMS message switched or reworded',
        'settings.team_alerts' => 'Team alerts changed',
        'payment.link_sent' => 'Payment link sent to the customer',
        'points.adjusted' => 'Loyalty points adjusted by hand',
        'points.balance_fixed' => 'Points balance set back to the ledger',
        'payment.method_switched' => 'Customer changed how they pay (payment link)',
        'shop.staff_action' => 'Change made by shop staff',
        'preorder.stock_arrived' => 'Pre-order stock arrived',
        'preorder.date_moved' => 'Pre-order date moved',
        'preorder.cancelled' => 'Pre-order cancelled by the customer',
        'preorder.confirmed' => 'Pre-order confirmed (the customer is asked to pay)',
        'preorder.declined' => 'Pre-order declined (the shop can\'t get it)',
        'seller.preorders_on' => 'Shop allowed pre-orders',
        'seller.preorders_off' => 'Shop no longer allowed pre-orders',
        'seller.coming_soon_on' => 'Shop allowed "coming soon"',
        'seller.coming_soon_off' => 'Shop no longer allowed "coming soon"',
        'island.created' => 'Island added',
        'island.updated' => 'Island edited',
        'island.activated' => 'Island switched on',
        'island.deactivated' => 'Island switched off',
        'seller.coverage' => 'Shop home island / delivery area changed by staff',
    ];

    public static function record(string $action, ?Model $subject = null, array $changes = []): ?AuditLog
    {
        try {
            $request = app()->bound('request') ? app('request') : null;

            return AuditLog::create([
                'user_id' => auth()->id(),
                'action' => Str::limit($action, 60, ''),
                'subject_type' => $subject ? get_class($subject) : null,
                'subject_id' => $subject?->getKey(),
                'changes' => $changes ?: null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 255, '') : null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
