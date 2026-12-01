<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Travel eSIMs, step 3 (docs/ESIM_PLAN.md): how an eSIM is doing at eSIM Access (installed, data
 * used, when it ends), top-ups (an order of their own, added to the eSIM they belong to), and the
 * reminders already sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('esim_orders', function (Blueprint $table) {
            $table->string('kind', 10)->default('new')->after('user_id'); // new: an eSIM; topup: data added to one
            $table->foreignId('parent_id')->nullable()->after('kind')->constrained('esim_orders')->nullOnDelete(); // the eSIM a top-up is for
            $table->string('esim_status', 30)->nullable()->after('status'); // eSIM Access's: GOT_RESOURCE, IN_USE, USED_UP, USED_EXPIRED...
            $table->string('smdp_status', 30)->nullable()->after('esim_status'); // RELEASED (not installed), ENABLED, DISABLED, DELETED...
            $table->unsignedBigInteger('total_volume')->nullable()->after('volume'); // bytes on the eSIM now (the plan plus top-ups)
            $table->unsignedBigInteger('data_used')->nullable()->after('total_volume');
            $table->timestamp('plan_expires_at')->nullable()->after('expires_at'); // when the data plan ends, once it started
            $table->timestamp('usage_checked_at')->nullable();
            $table->timestamp('low_data_notified_at')->nullable();
            $table->timestamp('expiry_notified_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('esim_orders', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'kind']);
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['kind', 'esim_status', 'smdp_status', 'total_volume', 'data_used', 'plan_expires_at', 'usage_checked_at', 'low_data_notified_at', 'expiry_notified_at', 'cancelled_at']);
        });
    }
};
