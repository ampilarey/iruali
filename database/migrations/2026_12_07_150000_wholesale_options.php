<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wholesale options: a variant a shop marks as its wholesale offer (a box, a carton), with min_quantity as
 * the fewest sold. products.has_wholesale follows the active variants, for the label and the shop's filter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->boolean('wholesale')->default(false);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('has_wholesale')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('has_wholesale'));
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('wholesale'));
    }
};
