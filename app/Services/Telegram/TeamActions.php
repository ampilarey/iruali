<?php

namespace App\Services\Telegram;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\ManualPaymentService;
use App\Services\ProductReviewService;
use App\Services\ShopApprovalService;
use App\Support\StaffAccess;
use RuntimeException;

/**
 * The iruali team's buttons under a team alert (a staff member's own chat or the team's group): approve a
 * new product or a shop's edit (or say why not), approve or decline a shop's application, and mark a bank
 * transfer paid. Whoever presses must have connected their own Telegram in Admin → My alerts and be allowed
 * the same page on the website, checked when they press. Anything that cannot be undone from Telegram
 * (declining, money) asks "Yes?" first. Every action is in the audit log as that person, from Telegram.
 */
class TeamActions
{
    /** Reasons offered when an edit is not approved (the shop is emailed the reason) */
    public const EDIT_REASONS = [
        1 => 'The photos are not clear enough or do not show the product.',
        2 => 'The name, description or details are not right for this product.',
        3 => 'The price looks wrong. Please check it.',
        4 => 'This product or change is not allowed on iruali.',
    ];

    public function __construct(
        protected ShopApprovalService $approvals,
        protected ProductReviewService $reviews,
        protected ManualPaymentService $payments,
    ) {}

    /** Whether this button belongs here. */
    public static function handles(string $data): bool
    {
        return (bool) preg_match('/^(pa|pc|pcr|sa|sr|bp|tback):/', $data);
    }

    /**
     * @return list<list<array{text: string, data?: string, url?: string}>>
     */
    public static function newProductButtons(Product $product): array
    {
        return [[['text' => 'Approve', 'data' => 'pa:'.$product->id], ['text' => 'Do not approve…', 'data' => 'prj:'.$product->id]], [['text' => 'See the product page', 'url' => route('products.show', $product)], ['text' => 'All products', 'url' => route('admin.products')]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function editButtons(ProductChangeRequest $change): array
    {
        return [[['text' => 'Approve', 'data' => 'pc:'.$change->id], ['text' => 'Do not approve…', 'data' => 'pcr:'.$change->id]], [['text' => 'See the changes', 'url' => route('admin.product-changes.show', $change)]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function shopButtons(User $seller): array
    {
        return [[['text' => 'Approve the shop', 'data' => 'sa:'.$seller->id], ['text' => 'Decline…', 'data' => 'sr:'.$seller->id]], [['text' => 'Open', 'url' => route('admin.sellers')]]];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function slipButtons(Order $order): array
    {
        // The part the slip is for (a pre-order's booking fee, its balance, or the whole order): an old
        // message never confirms a later part
        $part = \App\Services\BookingFeeService::nextPart($order) ?? 'full';

        return [[['text' => 'Mark paid…', 'data' => 'bp:'.$order->id.':'.$part], ['text' => 'See the slip', 'url' => route('admin.orders.show', $order)]]];
    }

    /**
     * A team button was pressed by this Telegram account. Returns [the answer, whether the buttons are done,
     * the buttons to show instead (a "Yes?" step), or null].
     *
     * @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null}
     */
    public function press(string $data, string $telegramUserId): array
    {
        $parts = explode(':', $data);
        $kind = $parts[0];
        $id = (int) ($parts[1] ?? 0);
        $step = $parts[2] ?? null;

        if ($kind === 'tback') {
            return ['Cancelled.', false, $this->original((string) ($parts[1] ?? ''), (int) ($parts[2] ?? 0))];
        }

        return match ($kind) {
            'pa' => $this->approveProduct($id, $telegramUserId),
            'pc' => $this->approveEdit($id, $telegramUserId),
            'pcr' => $this->rejectEdit($id, $step, $telegramUserId),
            'sa' => $this->approveShop($id, $telegramUserId),
            'sr' => $this->declineShop($id, $step, $telegramUserId),
            'bp' => $this->markPaid($id, (string) $step, ($parts[3] ?? null) === 'y', $telegramUserId),
            default => ['This button no longer works.', true, null],
        };
    }

    /** @return array{0: string, 1: bool, 2: null} */
    protected function approveProduct(int $id, string $from): array
    {
        $product = Product::with('seller')->find($id);
        if (! $product) {
            return ['This product is no longer there.', true, null];
        }
        if (! $actor = $this->actor($from, 'admin.products.approve')) {
            return [$this->notAllowed(), false, null];
        }
        if ($product->is_active) {
            return [$this->name($product).' is already live.', true, null];
        }
        // The button is for a new product only. One that was live before and is off now (the shop or an admin
        // switched it off, or the shop is suspended) is not switched back on from an old message
        if ($product->getAttribute('rejected_at') !== null) {
            return ['The shop was told '.$this->name($product).' is not approved. It comes back here when the shop changes it.', true, null];
        }
        if ($product->approved_at !== null) {
            return [$this->name($product).' was approved before and is switched off now. Open it on the website.', true, null];
        }
        if (! $product->seller || ! $product->seller->seller_approved || $product->seller->status === 'suspended') {
            return ['This shop is not approved (or is suspended), so its products cannot go live.', false, null];
        }
        $error = $this->approvals->approveProduct($product, $actor, 'telegram');

        return $error ? [$error, false, null] : [$this->name($product).' is live now (approved by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: null} */
    protected function approveEdit(int $id, string $from): array
    {
        $change = ProductChangeRequest::with('product')->find($id);
        if (! $change || ! $change->product) {
            return ['This change is no longer there.', true, null];
        }
        if (! $actor = $this->actor($from, 'admin.product-changes.approve')) {
            return [$this->notAllowed(), false, null];
        }
        if (! $change->isPending()) {
            return ['This change was already '.$this->changeStatus($change).'.', true, null];
        }
        try {
            $this->reviews->approve($change, $actor);
        } catch (RuntimeException $e) {
            return [$e->getMessage(), false, null];
        }
        $this->markTelegram('product.change_approved', $change->product, $actor);

        return ['The changes to '.$this->name($change->product).' are live (approved by '.$actor->name.'). The shop was emailed.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function rejectEdit(int $id, ?string $reason, string $from): array
    {
        $change = ProductChangeRequest::with('product')->find($id);
        if (! $change || ! $change->product) {
            return ['This change is no longer there.', true, null];
        }
        if (! $actor = $this->actor($from, 'admin.product-changes.reject')) {
            return [$this->notAllowed(), false, null];
        }
        if (! $change->isPending()) {
            return ['This change was already '.$this->changeStatus($change).'.', true, null];
        }
        if ($reason === null || ! isset(self::EDIT_REASONS[(int) $reason])) {
            // Pick the reason the shop is told (another reason: on the website)
            $rows = array_map(fn ($n, $text) => [['text' => $text, 'data' => 'pcr:'.$change->id.':'.$n]], array_keys(self::EDIT_REASONS), self::EDIT_REASONS);
            $rows[] = [['text' => 'Another reason (website)', 'url' => route('admin.product-changes.show', $change)], ['text' => 'Cancel', 'data' => 'tback:pc:'.$change->id]];

            return ['Why not? The shop is told.', false, $rows];
        }
        $this->reviews->reject($change, $actor, self::EDIT_REASONS[(int) $reason]);
        $this->markTelegram('product.change_rejected', $change->product, $actor);

        return ['The changes to '.$this->name($change->product).' were not approved ('.$actor->name.'): '.self::EDIT_REASONS[(int) $reason].' The shop was emailed.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: null} */
    protected function approveShop(int $id, string $from): array
    {
        $seller = User::find($id);
        if (! $seller) {
            return ['This application is no longer there.', true, null];
        }
        if (! $actor = $this->actor($from, 'admin.sellers.approve')) {
            return [$this->notAllowed(), false, null];
        }
        if ($seller->is_seller && $seller->seller_approved) {
            return [$seller->shopName().' is already approved.', true, null];
        }
        if (! $seller->is_seller) {
            return ['This application was declined or withdrawn. If it should be a shop after all, approve it on the website.', true, null];
        }
        $error = $this->approvals->approveShop($seller, $actor, 'telegram');

        return $error ? [$error, true, null] : [$seller->shopName().' is approved (by '.$actor->name.'). It can set up its shop now.', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function declineShop(int $id, ?string $step, string $from): array
    {
        $seller = User::find($id);
        if (! $seller) {
            return ['This application is no longer there.', true, null];
        }
        if (! $actor = $this->actor($from, 'admin.sellers.reject')) {
            return [$this->notAllowed(), false, null];
        }
        // Only an application still waiting: an old message never takes a working shop off the site
        if ($seller->seller_approved) {
            return [$seller->shopName().' is already approved. To stop a shop, suspend it on the website.', true, null];
        }
        if (! $seller->is_seller) {
            return ['This application was already declined.', true, null];
        }
        if ($step !== 'y') {
            return ['Decline '.$seller->shopName().'? Its seller access is removed.', false, [[['text' => 'Yes, decline', 'data' => 'sr:'.$seller->id.':y'], ['text' => 'Cancel', 'data' => 'tback:sa:'.$seller->id]]]];
        }
        $this->approvals->rejectShop($seller, $actor, 'telegram');

        return [$seller->shopName().'\'s application was declined (by '.$actor->name.').', true, null];
    }

    /** @return array{0: string, 1: bool, 2: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function markPaid(int $id, string $part, bool $yes, string $from): array
    {
        $order = Order::find($id);
        if (! $order || ! in_array($part, ['full', 'deposit', 'balance'], true)) {
            return ['This button no longer works. Open the order on the website.', true, null];
        }
        if (! $actor = $this->actor($from, 'admin.orders.confirm-payment')) {
            return [$this->notAllowed(), false, null];
        }
        if (! ManualPaymentService::awaiting($order) || $part !== (\App\Services\BookingFeeService::nextPart($order) ?? 'full')) {
            return ['Order '.$order->order_number.' is not waiting for this payment any more.', true, null];
        }
        // A bank transfer needs its slip: never marked paid from Telegram without one
        if ($order->payment_method === ManualPaymentService::TRANSFER && $order->payment_slip_uploaded_at === null) {
            return ['There is no slip for '.$order->order_number.' yet. Open the order on the website.', true, null];
        }
        if (! $yes) {
            return ['Did you see '.\App\Support\Money::format($order->cardAmount()).' for '.$order->order_number.' in the bank?', false,
                [[['text' => 'Yes, it is in the bank', 'data' => 'bp:'.$order->id.':'.$part.':y'], ['text' => 'Cancel', 'data' => 'tback:bp:'.$order->id]]]];
        }
        if (! $this->payments->confirm($order, $actor, null, $part)) {
            return ['Order '.$order->order_number.' could not be marked paid. Open it on the website.', false, null];
        }
        $this->markTelegram('payment.confirmed_manually', $order, $actor);

        return ['Order '.$order->order_number.' is paid (confirmed by '.$actor->name.'). The shops can send it.', true, null];
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>>|null the buttons a "Cancel" puts back */
    protected function original(string $kind, int $id): ?array
    {
        return match ($kind) {
            'pc' => ($change = ProductChangeRequest::find($id)) ? self::editButtons($change) : null,
            'sa' => ($seller = User::find($id)) ? self::shopButtons($seller) : null,
            'bp' => ($order = Order::find($id)) ? self::slipButtons($order) : null,
            default => app(TeamDecisions::class)->originalButtons($kind, $id),
        };
    }

    /**
     * The iruali staff member behind this Telegram account, if they may open this admin page: connected in
     * their own chat (Admin → My alerts) and still staff with a role the page is open to.
     */
    public function actor(string $telegramUserId, string $routeName): ?User
    {
        $link = TelegramLink::active()->where('chat_id', $telegramUserId)->where('scope', TelegramLink::TEAM)->with('user.roles')->first();
        $user = $link?->user;

        return $user && $user->isStaff() && StaffAccess::can($routeName, $user) ? $user : null;
    }

    protected function notAllowed(): string
    {
        return 'Only iruali staff who may do this on the website can use this button, after connecting their own Telegram in Admin → My alerts.';
    }

    /** The audit entry the service wrote is marked as done from Telegram, by this person. */
    protected function markTelegram(string $action, \Illuminate\Database\Eloquent\Model $subject, User $actor): void
    {
        $entry = \App\Models\AuditLog::where('action', $action)->where('subject_type', get_class($subject))->where('subject_id', $subject->getKey())->latest('id')->first();
        if ($entry) {
            $entry->forceFill(['user_id' => $actor->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();
        }
    }

    protected function name(Product $product): string
    {
        return (string) ($product->getTranslation('name', 'en', false) ?: 'The product');
    }

    protected function changeStatus(ProductChangeRequest $change): string
    {
        return match ($change->status) {
            ProductChangeRequest::APPROVED => 'approved',
            ProductChangeRequest::REJECTED => 'not approved',
            default => 'withdrawn or replaced by the shop',
        };
    }
}
