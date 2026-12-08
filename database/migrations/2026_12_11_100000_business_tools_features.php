<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 1 (docs/BUSINESS_TOOLS_BUILD.md): which features each shop has, at what price,
 * and the charges for them. A charge is taken from the shop's next payout (a seller_adjustments row)
 * or paid by transfer and recorded by an admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('feature', 30);
            $table->string('state', 10)->default('off'); // on, read_only, off
            $table->string('billing', 10)->nullable(); // one_time, monthly; null: free
            $table->decimal('price', 10, 2)->default(0); // MVR, GST included when iruali is registered
            $table->date('trial_until')->nullable(); // nothing is charged up to and including this day
            $table->date('billing_from')->nullable(); // the day it was first switched on
            $table->date('billed_until')->nullable(); // the last day covered by a monthly charge
            $table->timestamp('held_at')->nullable(); // read-only because a charge went unpaid
            $table->timestamp('asked_at')->nullable(); // the shop asked iruali to switch it on
            $table->string('note', 255)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'feature']);
        });

        Schema::create('shop_feature_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shop_feature_id')->constrained('shop_features')->cascadeOnDelete();
            $table->string('feature', 30);
            $table->date('period_from');
            $table->date('period_to')->nullable(); // null: a one-time charge
            $table->decimal('amount', 10, 2);
            $table->decimal('gst_amount', 10, 2)->default(0); // the GST in the amount, when iruali was registered
            $table->string('status', 10)->default('due'); // due, paid, waived, void
            $table->date('due_on');
            $table->date('paid_on')->nullable();
            $table->string('paid_by', 10)->nullable(); // payout, transfer
            $table->foreignId('seller_adjustment_id')->nullable()->constrained('seller_adjustments')->nullOnDelete();
            $table->string('reference', 100)->nullable(); // a transfer's reference
            $table->unsignedInteger('receipt_sequence')->nullable()->unique();
            $table->string('receipt_number', 30)->nullable()->unique();
            $table->timestamp('warned_at')->nullable(); // "turns read-only in 3 days" was sent
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->index(['status', 'due_on']);
        });

        Schema::table('seller_adjustments', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_feature_charge_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('seller_adjustments', function (Blueprint $table) {
            $table->dropIndex(['shop_feature_charge_id']);
            $table->dropColumn('shop_feature_charge_id');
        });
        Schema::dropIfExists('shop_feature_charges');
        Schema::dropIfExists('shop_features');
    }
};
