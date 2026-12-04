<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Up to three more videos after a product's first (docs/PRODUCT_PAGE_BUILD.md Part 3): a list of
 * {"provider", "id"} (App\Support\ProductVideo). The first stays in video_provider / video_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('extra_videos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('extra_videos');
        });
    }
};
