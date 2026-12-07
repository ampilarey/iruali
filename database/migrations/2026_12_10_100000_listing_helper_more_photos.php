<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The listing helper takes as many photos as a product shows (9: the main image and 8 more). An install
 * still on the old limit of 6 moves to 9; a limit an admin chose otherwise is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'ai_photos_per_listing')->where('value', '6')->update(['value' => '9']);
        Cache::forget('app_settings'); // Setting::CACHE_KEY
    }

    public function down(): void
    {
        // The limit stays as it is: an admin sets it under Admin → Listing helper
    }
};
