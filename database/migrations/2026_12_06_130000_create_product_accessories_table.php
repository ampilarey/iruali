<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Goes well with" (docs/PRODUCT_PAGE_BUILD.md Part 4): other products of the same shop shown with a product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_accessories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('accessory_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'accessory_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_accessories');
    }
};
