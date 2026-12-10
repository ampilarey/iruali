<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools part 12: when the shop that sent a bill or a payment voids it, the other side's inbox
 * item says so. One not yet confirmed becomes "withdrawn" and can no longer be confirmed; one already
 * confirmed keeps its status, with this date, so the other side is told to void its own copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_inbox', function (Blueprint $table) {
            $table->timestamp('withdrawn_at')->nullable()->after('result_id');
        });
    }

    public function down(): void
    {
        Schema::table('biz_inbox', function (Blueprint $table) {
            $table->dropColumn('withdrawn_at');
        });
    }
};
