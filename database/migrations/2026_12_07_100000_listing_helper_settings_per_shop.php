<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The listing helper's settings for one shop (App\Services\Ai\AiSettings::...For()). Every column is empty
 * (null) unless an admin set it for that shop: an empty one follows the common setting in Admin → Listing helper.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('ai_fee_mvr', 8, 2)->nullable();            // MVR per listing; 0 is free
            $table->unsignedSmallInteger('ai_daily_limit')->nullable(); // listings a day
            $table->unsignedInteger('ai_monthly_listings')->nullable(); // listings a month; 0 is no limit
            $table->decimal('ai_unpaid_limit_mvr', 10, 2)->nullable();  // unpaid fees that stop uploads; 0 is no limit
            $table->unsignedTinyInteger('ai_photos_per_listing')->nullable();
            $table->boolean('ai_web_lookup')->nullable();               // look the product up online
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ai_fee_mvr', 'ai_daily_limit', 'ai_monthly_listings', 'ai_unpaid_limit_mvr', 'ai_photos_per_listing', 'ai_web_lookup']);
        });
    }
};
