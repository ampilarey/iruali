<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor statistics of iruali's own (Admin → Analytics → Visitors): one row per storefront page seen. The
 * visitor is a daily-salted hash of the session (as the shopping funnel), never a person; where they came
 * from is a word (google, facebook, direct…), and rows are pruned after 90 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_views', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('session_hash', 64);
            $table->string('path', 255);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 20)->nullable(); // null: a page reached from another iruali page
            $table->string('source_host', 100)->nullable(); // for "other site": its address
            $table->string('device', 10);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['day', 'session_hash']);
            $table->index(['day', 'path']);
            $table->index(['day', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_views');
    }
};
