<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor statistics (VisitorStats): the Seller Centre and the admin area counted apart from the shop,
 * who was looking (a guest, a signed-in customer, a shop, the team), the island they shop for, and for
 * someone signed in a hash that stays the same from day to day, so people can be counted once over a
 * week or a month. Still no name, address or IP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->string('area', 10)->default('shop')->after('path'); // shop, seller, admin
            $table->string('who', 10)->default('guest')->after('area'); // guest, customer, seller, staff
            $table->unsignedBigInteger('island_id')->nullable()->after('who'); // the island chosen to shop for
            $table->string('account_hash', 64)->nullable()->after('session_hash'); // signed in: the same every day

            $table->index(['day', 'area', 'who']);
            $table->index(['day', 'island_id']);
        });
    }

    public function down(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropIndex(['day', 'area', 'who']);
            $table->dropIndex(['day', 'island_id']);
            $table->dropColumn(['area', 'who', 'island_id', 'account_hash']);
        });
    }
};
