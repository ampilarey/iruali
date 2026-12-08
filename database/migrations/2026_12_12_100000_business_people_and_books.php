<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 2 (docs/BUSINESS_TOOLS_BUILD.md): a shop's settings, its people (suppliers,
 * customers, workers) and its books (accounts, entries and their lines). Every table carries the
 * shop's id and is read through OfShop (app/Business/Models).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('kind', 20); // config('business.kinds')
            $table->date('closed_through')->nullable(); // nothing on or before this day can be posted or voided
            $table->boolean('allow_negative_stock')->default(false);
            $table->unsignedBigInteger('default_location_id')->nullable(); // part 3
            $table->timestamps();
        });

        Schema::create('biz_parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('id_number', 60)->nullable(); // ID card or business registration number
            $table->text('notes')->nullable();
            $table->boolean('is_supplier')->default(false);
            $table->boolean('is_customer')->default(false);
            $table->boolean('is_worker')->default(false);
            $table->unsignedSmallInteger('terms_days')->nullable(); // days to pay
            $table->decimal('credit_limit', 14, 2)->nullable();
            $table->boolean('archived')->default(false);
            $table->timestamps();

            $table->index(['shop_id', 'archived', 'name']);
        });

        Schema::create('biz_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('key', 60)->nullable(); // the starting accounts: cash, bank, receivable...; null for ones the shop adds
            $table->string('name', 100);
            $table->string('type', 10); // asset, liability, equity, income, expense
            $table->boolean('is_money')->default(false); // cash or bank: money in and out goes through these
            $table->boolean('archived')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'key']);
            $table->index(['shop_id', 'type']);
        });

        Schema::create('biz_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->string('description', 255);
            $table->string('source_type', 40)->nullable(); // what made it: opening, purchase, sale...
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('reverses_id')->nullable(); // this entry undoes that one
            $table->unsignedBigInteger('reversed_by_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'date']);
            $table->index(['shop_id', 'source_type', 'source_id']);
        });

        Schema::create('biz_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained('biz_entries')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('biz_accounts')->restrictOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('biz_parties')->restrictOnDelete();
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->string('memo', 255)->nullable();

            $table->index(['shop_id', 'account_id']);
            $table->index(['shop_id', 'party_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_entry_lines');
        Schema::dropIfExists('biz_entries');
        Schema::dropIfExists('biz_accounts');
        Schema::dropIfExists('biz_parties');
        Schema::dropIfExists('biz_settings');
    }
};
