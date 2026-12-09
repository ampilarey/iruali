<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools: a person's link to their own iruali account counts each time it is made or taken off
 * (account_version) and when that last happened (account_changed_at). A link the shop sends carries the
 * count it was made at, so a link sent before an unlink no longer works afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->unsignedInteger('account_version')->default(0);
            $table->timestamp('account_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->dropColumn(['account_version', 'account_changed_at']);
        });
    }
};
