<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A travel eSIM bought on iruali (docs/ESIM_PLAN.md, step 2): what was bought and for how much, what
 * it cost at eSIM Access, and the eSIM itself once issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('esim_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The plan as it was when bought (the catalogue changes)
            $table->string('package_code', 40);
            $table->string('slug', 80)->nullable();
            $table->string('package_name');
            $table->string('location_code', 30);
            $table->string('location_name')->nullable();
            $table->unsignedBigInteger('volume');
            $table->unsignedSmallInteger('duration');
            $table->unsignedTinyInteger('data_type')->default(1);
            $table->unsignedTinyInteger('active_type')->default(2);
            $table->boolean('can_top_up')->default(false);
            // Money: what the customer paid, and what it cost (1/10,000 USD, and MVR at that day's rate)
            $table->decimal('price', 12, 2);
            $table->unsignedBigInteger('cost_units');
            $table->decimal('usd_rate', 10, 4);
            $table->decimal('cost', 12, 2);
            // At eSIM Access
            $table->string('transaction_id', 50)->unique(); // ours: sent again, it is the same order
            $table->string('provider_order_no', 40)->nullable()->index();
            $table->string('esim_tran_no', 40)->nullable()->index();
            $table->string('iccid', 30)->nullable()->index();
            $table->text('activation_code')->nullable(); // encrypted: whoever has it can install the eSIM
            $table->string('qr_code_url')->nullable();
            $table->string('status', 20)->default('awaiting_payment'); // awaiting_payment, ordering, ready, failed, cancelled
            $table->string('failure')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable(); // install it before then
            $table->timestamps();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esim_orders');
    }
};
