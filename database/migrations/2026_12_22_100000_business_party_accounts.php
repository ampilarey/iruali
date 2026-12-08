<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools: a person in a shop's books linked to their own iruali account (a worker sees their
 * pay and shares, a customer without a shop sees and confirms the bills sent to them), and a customer's
 * answer on an invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['shop_id', 'user_id']);
        });
        Schema::table('biz_docs', function (Blueprint $table) {
            $table->string('customer_status', 12)->nullable(); // confirmed, questioned: the customer's own answer
            $table->string('customer_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('biz_docs', fn (Blueprint $table) => $table->dropColumn(['customer_status', 'customer_note']));
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'user_id']);
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
