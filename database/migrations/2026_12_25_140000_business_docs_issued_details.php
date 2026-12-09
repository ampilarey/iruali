<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools part 5: an invoice keeps the shop's details (name, and for a tax invoice its registered
 * name, TIN and address) and the buyer's (name, address, registration number) as they were when it was
 * issued, so later changes never alter it. Invoices issued before this show the details as they are now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_docs', function (Blueprint $table) {
            $table->json('issued_details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('biz_docs', function (Blueprint $table) {
            $table->dropColumn('issued_details');
        });
    }
};
