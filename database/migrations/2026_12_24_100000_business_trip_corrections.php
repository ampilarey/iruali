<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 8 corrections: a trip's catch line can be removed while the trip is open (its
 * stock move and income are reversed, or its invoice voided, and the line is kept with the time it was
 * removed), and share units take three decimals (1.125), as the website lets them be typed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_trip_outputs', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable()->after('entry_id');
        });
        Schema::table('biz_trip_members', function (Blueprint $table) {
            $table->decimal('units', 8, 3)->change();
        });
    }

    public function down(): void
    {
        Schema::table('biz_trip_members', function (Blueprint $table) {
            $table->decimal('units', 8, 2)->change();
        });
        Schema::table('biz_trip_outputs', function (Blueprint $table) {
            $table->dropColumn('voided_at');
        });
    }
};
