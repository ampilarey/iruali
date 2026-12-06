<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The listing helper no longer writes Dhivehi with every listing: a shop presses "Translate to Dhivehi" on the
 * product form when it wants a draft (App\Services\Ai\ListingTranslator). A saved "Write a Dhivehi draft"
 * switch is turned off; an admin can turn it on again under Admin → Listing helper → Limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('key', 'ai_write_dhivehi')->update(['value' => '0']);
        }
    }

    public function down(): void
    {
        // The switch stays as the admin last left it.
    }
};
