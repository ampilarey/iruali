<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 3 (docs/BUSINESS_TOOLS_BUILD.md): a shop's items, where they are kept, every stock
 * move (signed quantity, unit cost, value, balance after) and stock counts. Quantities are
 * decimal(14,3) (kg, litres or pieces), values decimal(14,2) MVR, unit costs decimal(14,4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_settings', function (Blueprint $table) {
            $table->json('units')->nullable(); // units the shop added to config('business.units')
        });

        Schema::create('biz_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->boolean('archived')->default(false);
            $table->timestamps();
        });

        Schema::create('biz_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('name_dv', 150)->nullable();
            $table->string('code', 60)->nullable();
            $table->string('unit', 20);
            $table->string('kind', 10)->default('goods'); // goods, raw, supply
            $table->boolean('tracks_stock')->default(true);
            $table->decimal('stock_qty', 14, 3)->default(0); // across every location
            $table->decimal('stock_value', 14, 2)->default(0); // what the stock cost: the sum of its moves' values
            $table->decimal('avg_cost', 14, 4)->default(0); // per unit; kept when the stock reaches zero
            $table->decimal('reorder_level', 14, 3)->nullable();
            $table->decimal('sale_price', 14, 2)->nullable();
            $table->boolean('gst_applies')->default(true);
            $table->timestamp('low_alerted_at')->nullable(); // the low-stock alert was sent; cleared once back above
            $table->boolean('archived')->default(false);
            $table->timestamps();

            $table->index(['shop_id', 'archived', 'name']);
        });

        Schema::create('biz_stock_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('biz_items')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('biz_locations')->cascadeOnDelete();
            $table->decimal('quantity', 14, 3)->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'item_id', 'location_id']);
            $table->index(['shop_id', 'item_id']);
        });

        Schema::create('biz_stock_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('biz_items')->restrictOnDelete();
            $table->foreignId('location_id')->constrained('biz_locations')->restrictOnDelete();
            $table->date('date');
            $table->string('kind', 20); // opening, receipt, issue, adjust, waste, count, process_in, process_out...
            $table->decimal('quantity', 14, 3); // above zero in, below zero out
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('value', 14, 2); // signed, like the quantity
            $table->decimal('balance_after', 14, 3); // the location's quantity after this move
            $table->string('reason', 255)->nullable();
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('key', 100)->nullable(); // a move made twice with the same key happens once
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'key']);
            $table->index(['shop_id', 'item_id', 'date']);
            $table->index(['shop_id', 'source_type', 'source_id']);
        });

        Schema::create('biz_stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('biz_locations')->restrictOnDelete();
            $table->date('date');
            $table->string('status', 10)->default('draft'); // draft, posted
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('biz_stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('stock_count_id')->constrained('biz_stock_counts')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('biz_items')->cascadeOnDelete();
            $table->decimal('expected', 14, 3); // what the books said when the count was started
            $table->decimal('counted', 14, 3)->nullable(); // empty: not counted, left as it is

            $table->unique(['shop_id', 'stock_count_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_stock_count_lines');
        Schema::dropIfExists('biz_stock_counts');
        Schema::dropIfExists('biz_stock_moves');
        Schema::dropIfExists('biz_stock_levels');
        Schema::dropIfExists('biz_items');
        Schema::dropIfExists('biz_locations');
        Schema::table('biz_settings', function (Blueprint $table) {
            $table->dropColumn('units');
        });
    }
};
