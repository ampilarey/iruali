<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 5 (docs/BUSINESS_TOOLS_BUILD.md): a GST-registered shop's invoices take their
 * number from the shop's iruali invoice series (tax_sequence); reminders to customers at most weekly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_docs', function (Blueprint $table) {
            $table->unsignedInteger('tax_sequence')->nullable()->after('number'); // the shop's iruali series (GstService)
            $table->index(['shop_id', 'tax_sequence']);
        });
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable(); // the last payment reminder sent to them
        });
        Schema::table('biz_settings', function (Blueprint $table) {
            $table->boolean('auto_remind')->default(false); // remind customers of overdue invoices each week
        });
    }

    public function down(): void
    {
        Schema::table('biz_settings', fn (Blueprint $table) => $table->dropColumn('auto_remind'));
        Schema::table('biz_parties', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
        Schema::table('biz_docs', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'tax_sequence']);
            $table->dropColumn('tax_sequence');
        });
    }
};
