<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 6 (docs/BUSINESS_TOOLS_BUILD.md): expenses (with a receipt photo on the private
 * disk) and money moved between accounts or put in and taken out by the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('biz_accounts')->restrictOnDelete(); // the expense category
            $table->decimal('amount', 14, 2); // before GST
            $table->decimal('gst', 14, 2)->default(0);
            $table->decimal('total', 14, 2);
            $table->date('date');
            $table->foreignId('party_id')->nullable()->constrained('biz_parties')->nullOnDelete();
            $table->foreignId('paid_from_id')->nullable()->constrained('biz_accounts')->restrictOnDelete(); // null: owed
            $table->foreignId('doc_id')->nullable()->constrained('biz_docs')->nullOnDelete(); // an owed expense is a purchase
            $table->string('receipt_path', 200)->nullable(); // private disk
            $table->unsignedBigInteger('trip_id')->nullable(); // part 8
            $table->string('note', 300)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('biz_entries')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'date']);
        });

        Schema::create('biz_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 10); // transfer, owner_in, owner_out
            $table->foreignId('from_account_id')->nullable()->constrained('biz_accounts')->restrictOnDelete();
            $table->foreignId('to_account_id')->nullable()->constrained('biz_accounts')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->string('note', 300)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('biz_entries')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_transfers');
        Schema::dropIfExists('biz_expenses');
    }
};
