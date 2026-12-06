<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Selling options that share one stock (App\Support\StockUnits): the product keeps its stock in one unit
 * (pieces, grams or millilitres) and each variant says how many of that unit it uses ("Box of 24": 24).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('shared_stock')->default(false);
            $table->string('stock_unit', 10)->nullable();
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unsignedInteger('units')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('units'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['shared_stock', 'stock_unit']));
    }
};
