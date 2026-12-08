<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 9 (docs/BUSINESS_TOOLS_BUILD.md): processing batches. Items go in, others
 * come out with the cost of what went in spread over them, and waste carries no cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->foreignId('location_id')->nullable()->constrained('biz_locations')->nullOnDelete();
            $table->string('method', 10)->default('weight'); // weight, share: how the cost is spread
            $table->string('status', 10)->default('posted'); // posted, void
            $table->string('note', 300)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'date']);
        });

        Schema::create('biz_batch_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained('biz_batches')->cascadeOnDelete();
            $table->string('direction', 5); // in, out, waste
            $table->foreignId('item_id')->nullable()->constrained('biz_items')->restrictOnDelete();
            $table->string('description', 200)->nullable(); // waste in words
            $table->decimal('quantity', 14, 3);
            $table->decimal('share', 8, 2)->nullable(); // an output's share of the cost (method "share")
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->decimal('value', 14, 2)->default(0);
            $table->foreignId('stock_move_id')->nullable()->constrained('biz_stock_moves')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_batch_lines');
        Schema::dropIfExists('biz_batches');
    }
};
