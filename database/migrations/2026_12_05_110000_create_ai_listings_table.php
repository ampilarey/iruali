<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The listing helper's drafts (App\Models\AiListing, docs/AI_LISTING_BUILD.md Part 2): a shop's photos of one
 * product, what the helper read from them, and the product they became. products.ai_listing_id lets an admin
 * open what the helper read for a product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete(); // the shop
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // who started it
            $table->string('status', 20)->default('reading')->index(); // reading, ready, used, failed, discarded
            $table->string('note', 200)->nullable(); // the shop's own line about the product ("the 500 g one")
            $table->json('photos')->nullable(); // private paths on the local disk, in the shop's order
            $table->json('read')->nullable(); // what was read from the label
            $table->json('found')->nullable(); // what was found online, with sources (Part 3)
            $table->json('draft')->nullable(); // the product form's fields and their marks
            $table->string('failure')->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->timestamps();
            $table->index(['seller_id', 'created_at']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('ai_listing_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['ai_listing_id']);
            $table->dropColumn('ai_listing_id');
        });
        Schema::dropIfExists('ai_listings');
    }
};
