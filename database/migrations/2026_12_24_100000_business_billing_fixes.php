<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools fees (docs/BUSINESS_TOOLS_BUILD.md, part 1), after review:
 *
 * - money columns are decimal(14,2), as everywhere in Business tools ("Numbers");
 * - `grace_until`: a feature is not turned read-only for an unpaid fee before this day ends (an admin
 *   switched it on while a fee was unpaid, or the shop was suspended);
 * - `receipt_details`: iruali's receipt keeps the shop's name, TIN and address and iruali's TIN as they
 *   were when it was issued, as the commission invoice does (seller_payouts.invoice_details).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_features', function (Blueprint $table) {
            $table->decimal('price', 14, 2)->default(0)->change();
            $table->date('grace_until')->nullable()->after('held_at');
        });

        Schema::table('shop_feature_charges', function (Blueprint $table) {
            $table->decimal('amount', 14, 2)->change();
            $table->decimal('gst_amount', 14, 2)->default(0)->change();
            $table->json('receipt_details')->nullable()->after('receipt_number');
        });
    }

    public function down(): void
    {
        Schema::table('shop_feature_charges', function (Blueprint $table) {
            $table->dropColumn('receipt_details');
            $table->decimal('amount', 10, 2)->change();
            $table->decimal('gst_amount', 10, 2)->default(0)->change();
        });

        Schema::table('shop_features', function (Blueprint $table) {
            $table->dropColumn('grace_until');
            $table->decimal('price', 10, 2)->default(0)->change();
        });
    }
};
