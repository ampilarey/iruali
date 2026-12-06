<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Telegram message that is a "card" for something that moves on (a shop's part of an order: "part:123"):
 * the bot edits it as the status changes (App\Services\Telegram\TelegramCards).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_messages', function (Blueprint $table) {
            $table->string('card', 40)->nullable()->after('event');
            $table->index('card');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_messages', function (Blueprint $table) {
            $table->dropIndex(['card']);
            $table->dropColumn('card');
        });
    }
};
