<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The listing helper for other shops (docs/AI_LISTING_BUILD.md, Part 5): which shops an admin allowed, their
 * free tries left, when they asked for it and when they agreed to its cost; and the fee charged per listing,
 * which is a deduction on the shop's next payout (seller_adjustments.ai_listing_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('ai_listings_allowed')->default(false);
            $table->timestamp('ai_listings_allowed_at')->nullable();
            $table->unsignedBigInteger('ai_listings_allowed_by')->nullable();
            $table->unsignedSmallInteger('ai_listing_free_left')->default(0);
            $table->timestamp('ai_listings_requested_at')->nullable();
            $table->timestamp('ai_listings_agreed_at')->nullable();
        });

        Schema::table('ai_listings', function (Blueprint $table) {
            $table->decimal('fee', 10, 2)->nullable(); // MVR charged; 0 for a free try; null: not charged (own shop, failed)
        });

        Schema::table('seller_adjustments', function (Blueprint $table) {
            $table->unsignedBigInteger('ai_listing_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('seller_adjustments', function (Blueprint $table) {
            $table->dropUnique(['ai_listing_id']);
            $table->dropColumn('ai_listing_id');
        });
        Schema::table('ai_listings', function (Blueprint $table) {
            $table->dropColumn('fee');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ai_listings_allowed', 'ai_listings_allowed_at', 'ai_listings_allowed_by', 'ai_listing_free_left', 'ai_listings_requested_at', 'ai_listings_agreed_at']);
        });
    }
};
