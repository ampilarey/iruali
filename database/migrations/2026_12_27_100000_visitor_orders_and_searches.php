<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor statistics (VisitorStats): the orders visitors placed, with where the visitor came from and
 * the island they shop for (which sources and islands turn into orders), and what people typed in the
 * search box with how many products it found (what they look for and do not find). Like page_views:
 * the visitor is a hash that changes daily, nothing names a person, and rows go after 90 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_orders', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('session_hash', 64);
            $table->unsignedBigInteger('order_id')->unique();
            $table->decimal('total', 12, 2)->default(0);
            $table->string('source', 20); // where the visitor arrived from (direct when not known)
            $table->unsignedBigInteger('island_id')->nullable();
            $table->string('who', 10)->default('guest');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['day', 'source']);
            $table->index(['day', 'island_id']);
        });

        Schema::create('site_searches', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('session_hash', 64);
            $table->string('term', 100); // as typed, in lower case
            $table->unsignedInteger('results');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['day', 'term']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_searches');
        Schema::dropIfExists('visitor_orders');
    }
};
