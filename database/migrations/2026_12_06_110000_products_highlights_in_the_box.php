<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product's key points and what is in the box (App\Support\ProductLists, docs/PRODUCT_PAGE_BUILD.md Part 2),
 * each {"en": ["…"], "dv": ["…"]}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('highlights')->nullable();
            $table->json('in_the_box')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['highlights', 'in_the_box']);
        });
    }
};
