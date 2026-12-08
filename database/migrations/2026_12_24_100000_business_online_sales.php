<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 10 (docs/BUSINESS_TOOLS_BUILD.md): the person a shop's online sales are owed by,
 * "iruali (online sales)", found by a fixed key rather than by its name (a shop may rename it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->string('system_key', 20)->nullable()->after('shop_id'); // "iruali": the online sales person
            $table->unique(['shop_id', 'system_key']);
        });
        // One made before the key, by its name: the first per shop
        $first = DB::table('biz_parties')->where('name', 'iruali (online sales)')->groupBy('shop_id')->selectRaw('MIN(id) AS id')->pluck('id');
        DB::table('biz_parties')->whereIn('id', $first)->update(['system_key' => 'iruali']);
    }

    public function down(): void
    {
        Schema::table('biz_parties', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'system_key']);
            $table->dropColumn('system_key');
        });
    }
};
