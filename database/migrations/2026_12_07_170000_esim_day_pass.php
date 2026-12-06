<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Day-pass eSIM plans (a fresh amount each day, for the days the customer picks): the number of days
 * bought, sent to eSIM Access as periodNum. Null for a fixed-data plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('esim_orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('period_num')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('esim_orders', function (Blueprint $table) {
            $table->dropColumn('period_num');
        });
    }
};
