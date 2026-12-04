<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The listing helper's calls to Claude and Gemini (App\Models\AiUsage): for the spending estimate,
 * the monthly limit and Admin → Listing helper → Use this month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // the shop, if any
            $table->unsignedBigInteger('ai_listing_id')->nullable()->index();
            $table->string('step', 20); // test, read, lookup, write
            $table->string('service', 20); // claude, gemini
            $table->string('model', 100);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedSmallInteger('searches')->default(0);
            $table->decimal('cost_usd', 12, 5)->default(0);
            $table->boolean('ok')->default(true);
            $table->string('failure')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
    }
};
