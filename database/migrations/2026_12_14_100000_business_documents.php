<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, parts 4 and 5 (docs/BUSINESS_TOOLS_BUILD.md): purchases and invoices (biz_docs and
 * their lines), payments to suppliers and from customers, and which documents each payment paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_docs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 10); // purchase, sale
            $table->unsignedInteger('seq')->nullable(); // the shop's own series per kind, from posting
            $table->string('number', 40)->nullable(); // P-000001; a sale's own number (part 5)
            $table->string('supplier_ref', 60)->nullable(); // the supplier's bill number
            $table->foreignId('party_id')->nullable()->constrained('biz_parties')->restrictOnDelete();
            $table->date('date');
            $table->date('due_date')->nullable();
            $table->string('status', 10)->default('posted'); // draft, posted, void
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('gst', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('paid', 14, 2)->default(0);
            $table->foreignId('location_id')->nullable()->constrained('biz_locations')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('biz_entries')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'kind', 'seq']);
            $table->index(['shop_id', 'kind', 'status', 'date']);
            $table->index(['shop_id', 'party_id']);
        });

        Schema::create('biz_doc_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('doc_id')->constrained('biz_docs')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('biz_items')->restrictOnDelete();
            $table->string('description', 200);
            $table->decimal('quantity', 14, 3);
            $table->string('unit', 20)->nullable();
            $table->decimal('unit_price', 14, 2);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('line_total', 14, 2); // before GST
            $table->decimal('gst', 14, 2)->default(0);
            $table->decimal('cost', 14, 2)->nullable(); // a sale line: what the stock cost when it left (part 5)
            $table->foreignId('stock_move_id')->nullable()->constrained('biz_stock_moves')->nullOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
        });

        Schema::create('biz_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('biz_parties')->restrictOnDelete();
            $table->string('direction', 3); // in (from a customer), out (to a supplier)
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->foreignId('account_id')->constrained('biz_accounts')->restrictOnDelete(); // cash, bank...
            $table->string('method', 20)->default('cash'); // cash, transfer, cheque, other
            $table->string('reference', 60)->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('biz_entries')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'party_id', 'direction']);
        });

        Schema::create('biz_payment_docs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained('biz_payments')->cascadeOnDelete();
            $table->foreignId('doc_id')->constrained('biz_docs')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);

            $table->unique(['shop_id', 'payment_id', 'doc_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_payment_docs');
        Schema::dropIfExists('biz_payments');
        Schema::dropIfExists('biz_doc_lines');
        Schema::dropIfExists('biz_docs');
    }
};
