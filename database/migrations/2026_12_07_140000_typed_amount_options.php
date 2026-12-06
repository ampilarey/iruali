<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A selling option whose amount the shopper types (App\Support\StockUnits): the option's units are the
 * step ("50 g"), the cart quantity is the number of steps, and min_quantity is the fewest steps sold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->boolean('typed_amount')->default(false);
            $table->unsignedInteger('min_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn(['typed_amount', 'min_quantity']));
    }
};
