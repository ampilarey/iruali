<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram's log keeps the message's id in its chat (so the bot can edit it later) and which try it was
 * (a message Telegram refused for now is tried again: App\Jobs\RetryTelegramMessage).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('message_id')->nullable()->after('chat_id');
            $table->unsignedTinyInteger('attempt')->default(1)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_messages', function (Blueprint $table) {
            $table->dropColumn(['message_id', 'attempt']);
        });
    }
};
