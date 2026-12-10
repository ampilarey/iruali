<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 10 (docs/BUSINESS_TOOLS_BUILD.md): a shop's listing linked to one of its stock
 * items. Business tools is then the master: the listing shows the whole number of listing units the
 * item's stock allows, and marketplace orders issue the item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_item_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('biz_items')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();
            $table->decimal('units', 14, 3); // the item's units in one listing unit: a 5 kg box of an item in kg is 5.000
            $table->timestamps();

            $table->unique(['shop_id', 'product_id', 'product_variant_id']); // a product is one shop's, so this is still one link per listing
            $table->index('product_id'); // the marketplace looks a listing up by product
            $table->index(['shop_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_item_listings');
    }
};
