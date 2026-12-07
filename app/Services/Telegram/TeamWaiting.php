<?php

namespace App\Services\Telegram;

use App\Models\CampaignProduct;
use App\Models\ItemRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\ReturnRequest;
use App\Models\SellerVerification;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\ManualPaymentService;
use App\Support\AdminInbox;
use App\Support\Money;
use App\Support\StaffAccess;
use Illuminate\Support\Str;

/**
 * /waiting in a staff member's own chat: the admin inbox on Telegram. First what is waiting (the inbox rows the
 * person may open), then a message for each thing they can decide from here, with its buttons: the oldest
 * three of each kind, and a line for the rest.
 */
class TeamWaiting
{
    public const EACH = 3;

    /**
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>, photo?: ?string}>
     */
    public function cards(User $staff): array
    {
        AdminInbox::reset(); // counted afresh: the poller is one long process
        $rows = collect(AdminInbox::all())->filter(fn ($row) => $row['count'] > 0 && ($row['route'] === '' || StaffAccess::can($row['route'], $staff)));
        $cards = [[
            'text' => $rows->isEmpty() ? 'Nothing is waiting for you. Well done.' : "Waiting for you:\n".$rows->map(fn ($row) => '• '.$row['label'].': '.$row['count'])->implode("\n"),
            'buttons' => $rows->isEmpty() ? [] : [[['text' => 'Open the inbox', 'url' => route('admin.inbox')]]],
        ]];

        foreach ($this->kinds() as [$route, $label, $url, $query, $card]) {
            if (! StaffAccess::can($route, $staff)) {
                continue;
            }
            $total = (clone $query)->count();
            foreach ((clone $query)->limit(self::EACH)->get() as $item) {
                $cards[] = $card($item);
            }
            if ($total > self::EACH) {
                $cards[] = ['text' => 'And '.($total - self::EACH).' more: '.$label.'.', 'buttons' => [[['text' => 'Open', 'url' => $url]]]];
            }
        }

        return $cards;
    }

    /**
     * Each kind of thing to decide: [the admin page it needs, its name, where the rest are, the query (oldest
     * first), how one is shown].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: \Illuminate\Database\Eloquent\Builder<covariant \Illuminate\Database\Eloquent\Model>, 4: \Closure}>
     */
    protected function kinds(): array
    {
        return [
            ['admin.products.approve', 'new products', route('admin.products'),
                Product::notSystem()->with('seller')->where('is_active', false)->whereNull('approved_at')->whereNull('rejected_at')->whereNull('item_request_id')->orderBy('id'),
                fn (Product $p) => ['text' => 'New product: '.$p->getTranslation('name', 'en', false).' ('.($p->seller?->shopName() ?? 'shop').")\n\n".TeamDetails::product($p)."\n".route('products.show', $p), 'buttons' => TeamActions::newProductButtons($p), 'photo' => TeamDetails::photo($p)]],
            ['admin.product-changes.approve', 'product edits', route('admin.product-changes'),
                ProductChangeRequest::pending()->whereHas('product')->with('product.seller')->orderBy('id'),
                fn (ProductChangeRequest $c) => ['text' => trim('Edit to review: '.$c->product?->getTranslation('name', 'en', false).' ('.($c->product?->seller?->shopName() ?? 'shop').")\n\n".TeamDetails::edit($c)), 'buttons' => TeamActions::editButtons($c)]],
            ['admin.sellers.approve', 'shop applications', route('admin.sellers'),
                User::where('is_seller', true)->where('seller_approved', false)->whereHas('roles', fn ($q) => $q->where('name', 'seller'))->orderBy('id'),
                fn (User $u) => ['text' => 'Shop application: '.$u->shopName().($u->city ? ' ('.$u->city.')' : '').'.', 'buttons' => TeamActions::shopButtons($u)]],
            ['admin.orders.confirm-payment', 'bank slips', route('admin.orders'),
                Order::where('payment_method', ManualPaymentService::TRANSFER)->where('payment_status', '!=', 'paid')->where('status', '!=', 'cancelled')->whereNotNull('payment_slip_uploaded_at')->orderBy('payment_slip_uploaded_at'),
                fn (Order $o) => ['text' => 'Bank slip to check: '.$o->order_number.', '.Money::format($o->cardAmount()).'.', 'buttons' => TeamActions::slipButtons($o)]],
            ['admin.returns.approve', 'return requests', route('admin.returns'),
                ReturnRequest::where('status', 'requested')->with('order')->orderBy('id'),
                fn (ReturnRequest $r) => ['text' => 'Return requested on '.$r->order?->order_number.': '.str_replace('_', ' ', (string) $r->reason).', '.Money::format((float) $r->items_value).' of items.', 'buttons' => TeamDecisions::returnButtons($r)]],
            ['admin.verifications.approve', 'business documents', route('admin.verifications'),
                SellerVerification::pending()->with('user')->orderBy('id'),
                fn (SellerVerification $v) => ['text' => 'Business documents to check: '.$v->user?->shopName().'.', 'buttons' => TeamDecisions::documentButtons($v)]],
            ['admin.campaigns.approve', 'campaign products', route('admin.campaigns.index'),
                CampaignProduct::whereNull('approved_at')->whereHas('campaign', fn ($q) => $q->where('is_active', true)->where('ends_at', '>=', now()))->with(['campaign', 'product', 'seller'])->orderBy('id'),
                fn (CampaignProduct $c) => ['text' => 'For '.$c->campaign?->name.': '.$c->product?->getTranslation('name', 'en', false).' at '.rtrim(rtrim(number_format((float) $c->discount_percent, 2, '.', ''), '0'), '.').'% off ('.($c->seller?->shopName() ?? 'shop').').', 'buttons' => TeamDecisions::campaignButtons($c)]],
            ['admin.orders.preorder-confirm', 'pre-orders to confirm', route('admin.orders'),
                Order::where('confirm_first', true)->whereNull('availability_confirmed_at')->whereNull('availability_declined_at')->where('status', '!=', 'cancelled')->orderBy('id'),
                fn (Order $o) => ['text' => 'Pre-order waiting for a yes: '.$o->order_number.', '.Money::format((float) $o->total_amount).'.', 'buttons' => TeamDecisions::preorderButtons($o)]],
            ['admin.item-requests.decline', 'item requests', route('admin.item-requests'),
                ItemRequest::where('status', ItemRequest::NEW)->orderBy('id'),
                fn (ItemRequest $r) => ['text' => 'Item request #'.$r->id.': '.Str::limit((string) $r->title, 80).' (x'.$r->quantity.').', 'buttons' => TeamDecisions::itemRequestButtons($r)]],
            ['admin.social.approve', 'social post drafts', route('admin.social'),
                SocialPost::where('status', 'pending')->orderBy('id'),
                fn (SocialPost $s) => ['text' => "Social post draft:\n".Str::limit((string) $s->message, 300), 'buttons' => TeamDecisions::socialButtons($s)]],
        ];
    }
}
