<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quantity prices (App\Support\QuantityPrices): a price per unit in MVR from a quantity up, on a product
 * without variants (products.wholesale_pricing, a column that was never used) or on a variant
 * (price_tiers). A product without variants can also be marked wholesale and have a minimum quantity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('wholesale')->default(false);
            $table->unsignedInteger('min_quantity')->nullable();
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->json('price_tiers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('price_tiers');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['wholesale', 'min_quantity']);
        });
    }
};
