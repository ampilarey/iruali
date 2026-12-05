<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A listing-helper draft made from a product page's address instead of photos (App\Jobs\ReadListingLink):
 * the address the shop pasted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_listings', function (Blueprint $table) {
            $table->string('source_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_listings', function (Blueprint $table) {
            $table->dropColumn('source_url');
        });
    }
};
