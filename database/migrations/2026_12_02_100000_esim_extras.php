<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Travel eSIMs: a voucher can be marked as a promo code for eSIMs (it then works there and nowhere
 * else), and a destination can carry a short coverage note written by the team.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->boolean('for_esim')->default(false);
        });
        Schema::table('esim_locations', function (Blueprint $table) {
            $table->string('note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn('for_esim');
        });
        Schema::table('esim_locations', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
