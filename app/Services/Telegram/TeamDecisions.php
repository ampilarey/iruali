<?php

namespace App\Services\Telegram;

use App\Models\Campaign;
use App\Models\CampaignProduct;
use App\Models\ItemRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ReturnRequest;
use App\Models\SellerVerification;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\ItemRequestService;
use App\Services\MessagingService;
use App\Services\PreorderConfirmService;
use App\Services\ReturnService;
use App\Services\SellerVerificationService;
use App\Services\ShopApprovalService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\StaffLockout;
use RuntimeException;

/**
 * More of the team's decisions by button (beside TeamActions): returns, business documents, a shop's bank
 * account, campaign products, pre-orders waiting for a yes, item requests, social post drafts, a review to hide,
 * a person to stop from messaging, a locked staff account, a shop to suspend, and a new product not to approve.
 * The rules are TeamActions' own: whoever presses connected their own Telegram and may do the same on the
 * website (config/staff.php), checked on each press; anything final asks "Yes?" first; a "no" comes with a reason
 * to pick, which the shop or customer is told; every action is in the audit log as that person, from Telegram;
 * and a button under an old message does nothing once the thing has been decided. Money is never sent from here:
 * an approved return's refund still waits for its second person on the website.
 */
class TeamDecisions extends TeamActions
{
    public const RETURN_REASONS = [
        1 => 'The return was asked for after the time allowed.',
        2 => 'The item was used or is not in the condition it was sent in.',
        3 => 'This kind of item cannot be returned (see the returns policy).',
        4 => 'The photos or details do not show the problem described. Please contact us with more.',
    ];

    public const DOCUMENT_REASONS = [
        1 => 'The documents cannot be read. Please upload clearer copies.',
        2 => 'The registration number or name does not match the documents.',
        3 => 'A document is missing or out of date.',
    ];

    public const REQUEST_REASONS = [
        1 => 'We cannot find a supplier for this item.',
        2 => 'This item cannot be brought to the Maldives or sold on iruali.',
        3 => 'We need more details to find it. Please send a new request with a link or photo.',
    ];

    /** @var array<string, string> button prefix => the admin page it stands for */
    public const KINDS = [
        'rta' => 'admin.returns.approve', 'rtr' => 'admin.returns.reject',
        'vfa' => 'admin.verifications.approve', 'vfr' => 'admin.verifications.reject',
        'bkv' => 'admin.sellers.bank.verify',
        'cpa' => 'admin.campaigns.approve', 'cpr' => 'admin.campaigns.reject',
        'poc' => 'admin.orders.preorder-confirm', 'pod' => 'admin.orders.preorder-decline',
        'ird' => 'admin.item-requests.decline',
        'spa' => 'admin.social.approve', 'spr' => 'admin.social.reject',
        'rvh' => 'admin.reviews.toggle',
        'mbk' => 'admin.messages.block',
        'ulk' => 'admin.users.unlock',
        'sus' => 'admin.sellers.suspend',
        'prj' => 'admin.products.reject',
    ];

    public static function handles(string $data): bool
    {
        return isset(self::KINDS[strtok($data, ':')]);
    }

    // ---- The buttons under each message ---------------------------------------------------------

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function returnButtons(ReturnRequest $return): array
    {
        return [[['text' => 'Approve…', 'data' => 'rta:'.$return->id], ['text' => 'Reject…', 'data' => 'rtr:'.$return->id]], [['text' => 'Open the return', 'url' => route('admin.returns.show', $return)]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function documentButtons(SellerVerification $verification): array
    {
        // The stamp: a decision counts only for the documents the message was about, not ones sent since
        $stamp = (int) $verification->updated_at?->getTimestamp();

        return [[['text' => 'Verify…', 'data' => 'vfa:'.$verification->id.':'.$stamp], ['text' => 'Reject…', 'data' => 'vfr:'.$verification->id.':'.$stamp]], [['text' => 'See the documents', 'url' => route('admin.verifications')]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function campaignButtons(CampaignProduct $participation): array
    {
        return [[['text' => 'Approve', 'data' => 'cpa:'.$participation->id], ['text' => 'Remove…', 'data' => 'cpr:'.$participation->id]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function preorderButtons(Order $order): array
    {
        return [[['text' => 'Confirm…', 'data' => 'poc:'.$order->id], ['text' => 'Cannot get it…', 'data' => 'pod:'.$order->id]], [['text' => 'Open the order', 'url' => route('admin.orders.show', $order)]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function itemRequestButtons(ItemRequest $request): array
    {
        return [[['text' => 'Give a price (website)', 'url' => route('admin.item-requests.show', $request)], ['text' => 'Decline…', 'data' => 'ird:'.$request->id]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function socialButtons(SocialPost $post): array
    {
        return [[['text' => 'Approve and post', 'data' => 'spa:'.$post->id], ['text' => 'Drop', 'data' => 'spr:'.$post->id]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function blockButtons(User $user, string $url): array
    {
        return [[['text' => 'Stop '.mb_substr($user->name, 0, 20).' messaging…', 'data' => 'mbk:'.$user->id], ['text' => 'Open', 'url' => $url]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function unlockButtons(User $user): array
    {
        return [[['text' => 'Unlock…', 'data' => 'ulk:'.$user->id], ['text' => 'Open', 'url' => route('admin.users')]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function suspendButtons(User $shop): array
    {
        return [[['text' => 'Suspend the shop…', 'data' => 'sus:'.$shop->id], ['text' => 'Open', 'url' => route('admin.sellers.performance', $shop)]]];
    }

    // ---- A press ----------------------------------------------------------------------------------

    /**
     * @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null}
     */
    public function press(string $data, string $telegramUserId): array
    {
        $parts = explode(':', $data);
        $kind = (string) array_shift($parts);
        $id = (int) array_shift($parts);
        $yes = end($parts) === 'y';
        if (! $actor = $this->actor($telegramUserId, self::KINDS[$kind] ?? '')) {
            return [$this->notAllowed(), false, null];
        }

        try {
            return match ($kind) {
                'rta' => $this->approveReturn($id, $yes, $actor),
                'rtr' => $this->rejectReturn($id, $parts[0] ?? null, $actor),
                'vfa' => $this->verifyDocuments($id, (int) ($parts[0] ?? 0), $yes, $actor),
                'vfr' => $this->rejectDocuments($id, (int) ($parts[0] ?? 0), $parts[1] ?? null, $actor),
                'bkv' => $this->verifyBank($id, $yes, $actor),
                'cpa' => $this->approveCampaign($id, $actor),
                'cpr' => $this->removeCampaign($id, $yes, $actor),
                'poc' => $this->preorder($id, true, $yes, $actor),
                'pod' => $this->preorder($id, false, $yes, $actor),
                'ird' => $this->declineRequest($id, $parts[0] ?? null, $actor),
                'spa' => $this->social($id, true, $actor),
                'spr' => $this->social($id, false, $actor),
                'rvh' => $this->hideReview($id, $yes, $actor),
                'mbk' => $this->block($id, $yes, $actor),
                'ulk' => $this->unlock($id, $yes, $actor),
                'sus' => $this->suspend($id, $yes, $actor),
                'prj' => $this->rejectProduct($id, $parts[0] ?? null, $actor),
                default => ['This button no longer works.', true, null],
            };
        } catch (RuntimeException $e) {
            return [$e->getMessage(), false, null];
        }
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>>|null the buttons a "Cancel" puts back */
    public function originalButtons(string $kind, int $id): ?array
    {
        return match ($kind) {
            'rt' => ($return = ReturnRequest::find($id)) ? self::returnButtons($return) : null,
            'vf' => ($verification = SellerVerification::find($id)) ? self::documentButtons($verification) : null,
            'cp' => ($participation = CampaignProduct::find($id)) ? self::campaignButtons($participation) : null,
            'po' => ($order = Order::find($id)) ? self::preorderButtons($order) : null,
            'ir' => ($request = ItemRequest::find($id)) ? self::itemRequestButtons($request) : null,
            'ul' => ($user = User::find($id)) ? self::unlockButtons($user) : null,
            'su' => ($shop = User::find($id)) ? self::suspendButtons($shop) : null,
            'pa' => ($product = Product::find($id)) ? TeamActions::newProductButtons($product) : null,
            default => null,
        };
    }

    /**
     * "Yes?" before something final.
     *
     * @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>}
     */
    protected function ask(string $question, string $yesLabel, string $yesData, string $backKind, int $id): array
    {
        return [$question, false, [[['text' => $yesLabel, 'data' => $yesData], ['text' => 'Cancel', 'data' => 'tback:'.$backKind.':'.$id]]]];
    }

    /**
     * The reasons to pick from; the last row opens the website for another reason, or cancels.
     *
     * @param  array<int, string>  $reasons
     * @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>}
     */
    protected function reasons(array $reasons, string $prefix, string $url, string $backKind, int $id, string $who): array
    {
        $rows = array_map(fn ($n, $text) => [['text' => $text, 'data' => $prefix.':'.$n]], array_keys($reasons), $reasons);
        $rows[] = [['text' => 'Another reason (website)', 'url' => $url], ['text' => 'Cancel', 'data' => 'tback:'.$backKind.':'.$id]];

        return ['Why? '.$who.' is told.', false, $rows];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function approveReturn(int $id, bool $yes, User $actor): array
    {
        $return = ReturnRequest::with('order')->find($id);
        if (! $return || ! $return->order) {
            return ['This return is no longer there.', true, null];
        }
        if ($return->status !== 'requested') {
            return ['This return was already '.$return->status.'.', true, null];
        }
        $returns = app(ReturnService::class);
        // What the website suggests: the items' value (nothing on an unpaid order), back in stock unless damaged
        $refund = $return->order->payment_status === 'paid' ? $returns->suggestedRefund($return) : 0.0;
        $restock = ! in_array($return->reason, ['damaged', 'faulty'], true);
        if (! $yes) {
            return $this->ask('Approve the return on '.$return->order->order_number.' with a refund of '.Money::format($refund).($restock ? ', items back in stock' : ', items not restocked').'? For another amount, use the website.',
                'Yes, approve', 'rta:'.$return->id.':y', 'rt', $return->id);
        }
        if (! $returns->approve($return, $refund, $restock, null, $actor)) {
            return ['This return cannot be approved with '.Money::format($refund).' from here. Open it on the website.', false, null];
        }
        $this->telegramAudit('return.approved', $return, $actor, ['refund' => $refund, 'order_number' => $return->order->order_number]);

        return ['Return on '.$return->order->order_number.' approved (by '.$actor->name.'): '.Money::format($refund).' to refund'.($refund > 0 ? ', which a second person sends on the website' : '').'. The customer was told.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function rejectReturn(int $id, ?string $reason, User $actor): array
    {
        $return = ReturnRequest::with('order')->find($id);
        if (! $return || ! $return->order) {
            return ['This return is no longer there.', true, null];
        }
        if ($return->status !== 'requested') {
            return ['This return was already '.$return->status.'.', true, null];
        }
        if (! isset(self::RETURN_REASONS[(int) $reason])) {
            return $this->reasons(self::RETURN_REASONS, 'rtr:'.$return->id, route('admin.returns.show', $return), 'rt', $return->id, 'The customer');
        }
        if (! app(ReturnService::class)->reject($return, self::RETURN_REASONS[(int) $reason], $actor)) {
            return ['This return was already handled.', true, null];
        }
        $this->telegramAudit('return.rejected', $return, $actor, ['order_number' => $return->order->order_number]);

        return ['Return on '.$return->order->order_number.' rejected (by '.$actor->name.'): '.self::RETURN_REASONS[(int) $reason], true, null];
    }

    /** The verification, when it is still the one the message was about. */
    protected function documents(int $id, int $stamp): SellerVerification
    {
        $verification = SellerVerification::with('user')->find($id);
        if (! $verification || ! $verification->user) {
            throw new RuntimeException('These documents are no longer there.');
        }
        if ((int) $verification->updated_at?->getTimestamp() !== $stamp && $verification->isPending()) {
            throw new RuntimeException('This shop sent new documents since this message. Open them on the website before deciding.');
        }

        return $verification;
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function verifyDocuments(int $id, int $stamp, bool $yes, User $actor): array
    {
        $verification = $this->documents($id, $stamp);
        $shop = (string) $verification->user?->shopName();
        if (! $verification->isPending()) {
            return [$shop.'\'s documents were already '.$verification->status.'.', true, null];
        }
        if (! $yes) {
            return $this->ask('Have you looked at '.$shop.'\'s documents? It will show "Verified business".', 'Yes, verify', 'vfa:'.$verification->id.':'.$stamp.':y', 'vf', $verification->id);
        }
        app(SellerVerificationService::class)->approve($verification, $actor);
        $this->markTelegram('seller.verification_approved', $verification->user, $actor);

        return [$shop.' is now a verified business (by '.$actor->name.'). The shop was emailed.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function rejectDocuments(int $id, int $stamp, ?string $reason, User $actor): array
    {
        $verification = $this->documents($id, $stamp);
        $shop = (string) $verification->user?->shopName();
        if (! $verification->isPending()) {
            return [$shop.'\'s documents were already '.$verification->status.'.', true, null];
        }
        if (! isset(self::DOCUMENT_REASONS[(int) $reason])) {
            return $this->reasons(self::DOCUMENT_REASONS, 'vfr:'.$verification->id.':'.$stamp, route('admin.verifications'), 'vf', $verification->id, 'The shop');
        }
        app(SellerVerificationService::class)->reject($verification, $actor, self::DOCUMENT_REASONS[(int) $reason]);
        $this->markTelegram('seller.verification_rejected', $verification->user, $actor);

        return [$shop.'\'s documents were rejected (by '.$actor->name.'): '.self::DOCUMENT_REASONS[(int) $reason], true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function verifyBank(int $id, bool $yes, User $actor): array
    {
        $shop = User::with('bankAccount')->find($id);
        $account = $shop?->bankAccount;
        if (! $shop || ! $account) {
            return ['This shop has no bank account to check.', true, null];
        }
        if ($account->verified_at) {
            return [$shop->shopName().'\'s bank account is already marked as verified.', true, null];
        }
        if (! $yes) {
            return [$shop->shopName().': have you checked the account name and number against the shop?', false, [[['text' => 'Yes, it is right', 'data' => 'bkv:'.$shop->id.':y'], ['text' => 'Open', 'url' => route('admin.sellers')]]]];
        }
        $account->forceFill(['verified_at' => now()])->save();
        $this->telegramAudit('seller.bank_verified', $shop, $actor, ['shop' => $shop->shopName()]);

        return [$shop->shopName().'\'s bank account is marked as verified (by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: null} */
    protected function approveCampaign(int $id, User $actor): array
    {
        $participation = CampaignProduct::with('campaign')->find($id);
        $campaign = $participation?->campaign;
        if (! $participation || ! $campaign instanceof Campaign) {
            return ['This product is no longer in the campaign.', true, null];
        }
        if ($participation->approved_at) {
            return ['Already approved for '.$campaign->name.'.', true, null];
        }
        $product = Product::withTrashed()->find($participation->product_id);
        if ($product && ! $campaign->acceptsProduct($product)) {
            return ['This product is not one of the brand\'s products, so it cannot join this campaign.', false, null];
        }
        $participation->update(['approved_at' => now()]);
        $this->telegramAudit('campaign.product_approved', $campaign, $actor, ['product' => $product?->getTranslation('name', 'en', false)]);

        return [($product?->getTranslation('name', 'en', false) ?: 'The product').' is in '.$campaign->name.' (approved by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function removeCampaign(int $id, bool $yes, User $actor): array
    {
        $participation = CampaignProduct::with('campaign')->find($id);
        $campaign = $participation?->campaign;
        if (! $participation || ! $campaign instanceof Campaign) {
            return ['This product is no longer in the campaign.', true, null];
        }
        if (! $yes) {
            return $this->ask('Remove this product from '.$campaign->name.'?', 'Yes, remove', 'cpr:'.$participation->id.':y', 'cp', $participation->id);
        }
        $participation->delete();
        $this->telegramAudit('campaign.product_removed', $campaign, $actor, ['product_id' => $participation->product_id]);

        return ['Removed from '.$campaign->name.' (by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function preorder(int $id, bool $confirm, bool $yes, User $actor): array
    {
        $order = Order::find($id);
        if (! $order) {
            return ['This order is no longer there.', true, null];
        }
        if (! $order->awaitingConfirmation()) {
            return ['Order '.$order->order_number.' is not waiting for a confirmation any more.', true, null];
        }
        if (! $yes) {
            return $confirm
                ? $this->ask('Confirm the shop can get '.$order->order_number.'? The customer is sent a link to pay.', 'Yes, confirm', 'poc:'.$order->id.':y', 'po', $order->id)
                : $this->ask('Cancel '.$order->order_number.' because it cannot be got? The customer is told.', 'Yes, cancel it', 'pod:'.$order->id.':y', 'po', $order->id);
        }
        $service = app(PreorderConfirmService::class);
        if (! ($confirm ? $service->confirm($order, $actor) : $service->decline($order, $actor))) {
            return ['Order '.$order->order_number.' is not waiting for a confirmation any more.', true, null];
        }

        $this->markTelegram($confirm ? 'preorder.confirmed' : 'preorder.declined', $order, $actor);

        return [$confirm
            ? 'Order '.$order->order_number.' confirmed (by '.$actor->name.'). The customer was sent a link to pay '.Money::format($order->cardAmount()).'.'
            : 'Order '.$order->order_number.' cancelled (by '.$actor->name.'): it cannot be got. The customer was told.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function declineRequest(int $id, ?string $reason, User $actor): array
    {
        $request = ItemRequest::find($id);
        if (! $request) {
            return ['This request is no longer there.', true, null];
        }
        if (! $request->canCancel() || $request->status === ItemRequest::DECLINED) {
            return ['This request has already been ordered, declined or cancelled.', true, null];
        }
        if (! isset(self::REQUEST_REASONS[(int) $reason])) {
            return $this->reasons(self::REQUEST_REASONS, 'ird:'.$request->id, route('admin.item-requests.show', $request), 'ir', $request->id, 'The customer');
        }
        app(ItemRequestService::class)->decline($request, $actor, self::REQUEST_REASONS[(int) $reason]);
        $this->markTelegram('item_request.declined', $request, $actor);

        return ['Item request #'.$request->id.' declined (by '.$actor->name.'): '.self::REQUEST_REASONS[(int) $reason], true, null];
    }

    /** @return array{0: string, 1: bool, 2: null} */
    protected function social(int $id, bool $approve, User $actor): array
    {
        $post = SocialPost::find($id);
        if (! $post) {
            return ['This draft is no longer there.', true, null];
        }
        if ($post->status !== 'pending') {
            return ['This draft was already '.$post->status.'.', true, null];
        }
        if (! $approve) {
            $post->forceFill(['status' => 'rejected'])->save();

            return ['Draft dropped (by '.$actor->name.').', true, null];
        }
        if (empty($post->channels)) {
            return ['Choose at least one channel for this post on the website first.', false, null];
        }
        $post->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'scheduled_at' => now()])->save();
        $this->telegramAudit('social.approved', $post, $actor, ['channels' => $post->channels]);

        return ['Approved (by '.$actor->name.'); it posts within 5 minutes.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function hideReview(int $id, bool $yes, User $actor): array
    {
        $review = ProductReview::find($id);
        if (! $review) {
            return ['This review is no longer there.', true, null];
        }
        if (! $review->is_approved) {
            return ['This review is already hidden.', true, null];
        }
        if (! $yes) {
            return ['Hide this review from the shop? It can be shown again on the website.', false, [[['text' => 'Yes, hide it', 'data' => 'rvh:'.$review->id.':y']]]];
        }
        $review->update(['is_approved' => false]);
        $this->telegramAudit('review.hidden', $review, $actor, ['product_id' => $review->product_id]);

        return ['Review hidden (by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function block(int $id, bool $yes, User $actor): array
    {
        $user = User::find($id);
        if (! $user) {
            return ['This person is no longer there.', true, null];
        }
        if ($user->isStaff()) {
            return ['iruali staff are not blocked from here.', true, null];
        }
        if ($user->messaging_blocked_at !== null) {
            return [$user->name.' is already stopped from sending messages.', true, null];
        }
        if (! $yes) {
            return ['Stop '.$user->name.' from sending messages? It can be undone on the website.', false, [[['text' => 'Yes, stop them', 'data' => 'mbk:'.$user->id.':y']]]];
        }
        app(MessagingService::class)->block($user, $actor, true);
        $this->markTelegram('messaging.blocked', $user, $actor);

        return [$user->name.' can no longer send messages (stopped by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function unlock(int $id, bool $yes, User $actor): array
    {
        $user = User::find($id);
        if (! $user || ! $user->isStaff()) {
            return ['This staff account is no longer there.', true, null];
        }
        if ((int) $user->id === (int) $actor->id) {
            return ['Nobody unlocks their own account. Ask another admin.', false, null];
        }
        if (! $yes) {
            return $this->ask('Unlock '.$user->email.'? Only if you know it was them typing the wrong password.', 'Yes, unlock', 'ulk:'.$user->id.':y', 'ul', $user->id);
        }
        StaffLockout::unlock($user);
        $this->telegramAudit('staff.unlocked', $user, $actor, []);

        return [$user->name.' can sign in again (unlocked by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function suspend(int $id, bool $yes, User $actor): array
    {
        $shop = User::find($id);
        if (! $shop || ! $shop->is_seller) {
            return ['This shop is no longer there.', true, null];
        }
        if ($shop->status === 'suspended') {
            return [$shop->shopName().' is already suspended.', true, null];
        }
        if (! $yes) {
            return $this->ask('Suspend '.$shop->shopName().'? Every product of its comes off the shop at once.', 'Yes, suspend', 'sus:'.$shop->id.':y', 'su', $shop->id);
        }
        if ($error = app(ShopApprovalService::class)->suspendShop($shop, $actor, 'telegram')) {
            return [$error, true, null];
        }

        return [$shop->shopName().' is suspended and its products are off the shop (by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function rejectProduct(int $id, ?string $reason, User $actor): array
    {
        $product = Product::find($id);
        if (! $product) {
            return ['This product is no longer there.', true, null];
        }
        if ($product->is_active || $product->approved_at !== null) {
            return ['This product was approved already.', true, null];
        }
        if ($product->getAttribute('rejected_at') !== null) {
            return ['The shop was already told this product is not approved.', true, null];
        }
        if (! isset(self::EDIT_REASONS[(int) $reason])) {
            return $this->reasons(self::EDIT_REASONS, 'prj:'.$product->id, route('admin.products'), 'pa', $product->id, 'The shop');
        }
        if ($error = app(ShopApprovalService::class)->rejectProduct($product, $actor, self::EDIT_REASONS[(int) $reason], 'telegram')) {
            return [$error, true, null];
        }

        return [$this->name($product).' was not approved (by '.$actor->name.'): '.self::EDIT_REASONS[(int) $reason].' The shop was told.', true, null];
    }

    /** An audit entry for something done here (the service keeps none of its own), as this person from Telegram. */
    protected function telegramAudit(string $action, \Illuminate\Database\Eloquent\Model $subject, User $actor, array $details): void
    {
        Audit::record($action, $subject, $details + ['source' => 'telegram'])?->forceFill(['user_id' => $actor->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();
    }
}
