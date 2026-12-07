<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockAlert;
use App\Notifications\BackInStock;
use Illuminate\Support\Facades\Notification;
use Throwable;

class StockAlertService
{
    /**
     * Email everyone waiting for this product (not a particular variant), once, when it comes back in stock.
     */
    public function productRestocked(Product $product): void
    {
        $this->notify(StockAlert::where('product_id', $product->id)->whereNull('product_variant_id')->where('for_launch', false)->whereNull('notified_at')->get(), $product, null);
        // Shoppers who asked about it while it was "coming soon" hear that it is on sale
        app(ComingSoonService::class)->notify($product);
    }

    /**
     * Email everyone waiting for this exact variant (size, colour...) when it is restocked.
     */
    public function variantRestocked(ProductVariant $variant): void
    {
        $product = $variant->product;
        if (! $product || ! $product->is_active) {
            return;
        }

        $this->notify(StockAlert::where('product_variant_id', $variant->id)->whereNull('notified_at')->get(), $product, $variant);
    }

    protected function notify($alerts, Product $product, ?ProductVariant $variant): void
    {
        $alerts->each(function (StockAlert $alert) use ($product, $variant) {
            try {
                Notification::route('mail', $alert->email)->notify((new BackInStock($product, $variant))->locale($alert->locale));
                // And on Telegram, for a customer who connected theirs
                if ($alert->user_id && ($user = \App\Models\User::find($alert->user_id)) && \App\Services\Telegram::configured()) {
                    app(\App\Services\Telegram\TelegramSender::class)->notify($user, \App\Services\Telegram\TelegramText::customer('wishlist',
                        \Illuminate\Support\Str::limit((string) $product->name, 80).($variant ? ' ('.$variant->displayName().')' : '').' is back in stock.', route('products.show', $product)));
                }
                $alert->update(['notified_at' => now()]);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
