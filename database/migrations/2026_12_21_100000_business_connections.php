<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 12 (docs/BUSINESS_TOOLS_BUILD.md): trade connections. Two shops link the person
 * each keeps for the other; an invoice one posts lands in the other's inbox as a bill to confirm, and
 * a payment one records asks the other to confirm it. Each side keeps only its own records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('party_id')->constrained('biz_parties')->cascadeOnDelete(); // the other business in this shop's books
            $table->foreignId('other_shop_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('invited'); // invited, linked, ended
            $table->string('code_hash', 64)->nullable(); // sha256 of the invite code; cleared once used
            $table->timestamp('linked_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique('code_hash');
            $table->index(['shop_id', 'status']);
            $table->index('other_shop_id'); // the other side of a link looks it up (BusinessInvites); not a composite, so shop_id-first does not apply
        });

        Schema::create('biz_inbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete(); // for whom
            $table->foreignId('from_shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 10); // bill, payment
            $table->unsignedBigInteger('source_id'); // the sender's document or payment
            $table->json('payload'); // what was sent: number, date, lines, total
            $table->string('status', 12)->default('waiting'); // waiting, confirmed, questioned
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('result_id')->nullable(); // the purchase or payment it made here
            $table->timestamps();

            $table->unique(['shop_id', 'from_shop_id', 'kind', 'source_id']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('biz_item_maps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('from_shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('their_item', 200); // the seller's item id or line words
            $table->foreignId('item_id')->constrained('biz_items')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'from_shop_id', 'their_item']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biz_item_maps');
        Schema::dropIfExists('biz_inbox');
        Schema::dropIfExists('biz_links');
    }
};
