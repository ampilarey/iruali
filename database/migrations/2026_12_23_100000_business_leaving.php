<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, leaving (part 13): when a feature is switched off, or the shop closes, its records
 * stay readable (and downloadable) for 90 days from this moment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_features', function (Blueprint $table) {
            $table->timestamp('turned_off_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_features', fn (Blueprint $table) => $table->dropColumn('turned_off_at'));
    }
};
