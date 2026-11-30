<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram notifications for shops and customers (docs/TELEGRAM_PLAN.md): the chats that were
 * connected, the one-time codes that connect them, and a log of what was sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // who connected it
            $table->foreignId('shop_id')->nullable()->constrained('users')->cascadeOnDelete(); // the shop (its owner's account); null for a customer
            $table->string('scope', 20); // customer, shop_owner, shop_group, shop_staff
            $table->string('chat_id', 40);
            $table->string('chat_type', 20)->default('private');
            $table->string('chat_title')->nullable();
            $table->json('events')->nullable(); // the events switched on; null = all the scope may get
            $table->boolean('active')->default(true);
            $table->string('stopped_reason', 30)->nullable();
            $table->timestamp('last_delivered_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'active']);
            $table->index(['user_id', 'scope']);
            $table->index('chat_id');
        });

        Schema::create('telegram_connect_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('scope', 20);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_link_id')->nullable()->constrained()->nullOnDelete();
            $table->string('chat_id', 40);
            $table->string('event', 40);
            $table->text('text');
            $table->string('status', 20); // sent, failed
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_messages');
        Schema::dropIfExists('telegram_connect_codes');
        Schema::dropIfExists('telegram_links');
    }
};
