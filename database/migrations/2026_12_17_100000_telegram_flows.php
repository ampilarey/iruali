<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 7 (docs/BUSINESS_TOOLS_BUILD.md): a guided entry on Telegram (Bought, Sold,
 * Paid a supplier, Got paid, Expense, Count), one per chat, asked one thing at a time, forgotten
 * after 30 minutes. Nothing is posted until "Confirm".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_flows', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id', 40)->unique();
            $table->string('from_id', 40); // the Telegram account that started it
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('flow', 20);
            $table->string('step', 20);
            $table->json('data')->nullable();
            $table->unsignedTinyInteger('misses')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_flows');
    }
};
