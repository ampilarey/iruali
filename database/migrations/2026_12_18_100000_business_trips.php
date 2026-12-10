<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business tools, part 8 (docs/BUSINESS_TOOLS_BUILD.md): assets (a boat, a field) with their usual
 * share plan, trips (or harvests), who took part and their share units, what came back, and the
 * settlement. Payments against shares owed are ordinary payments marked with that account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biz_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('kind', 10)->default('boat'); // boat, field, other
            $table->json('share_plan')->nullable(); // {"asset": 2, "captain": 2, "crew": 1}
            $table->boolean('archived')->default(false);
            $table->timestamps();
        });

        Schema::create('biz_trips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('biz_assets')->restrictOnDelete();
            $table->string('name', 100);
            $table->date('started_on');
            $table->date('ended_on')->nullable();
            $table->string('status', 10)->default('open'); // open, settled, void
            $table->decimal('owner_cut_pct', 5, 2)->nullable(); // taken off the profit before shares; none by default
            $table->string('loss_rule', 10)->default('owner'); // owner: the owner carries a loss; carry: into the asset's next trip
            $table->decimal('carried_in', 14, 2)->default(0); // a loss carried in from the asset's last trip
            $table->foreignId('carried_from_id')->nullable()->constrained('biz_trips')->nullOnDelete();
            $table->decimal('income', 14, 2)->nullable(); // at settlement
            $table->decimal('expenses', 14, 2)->nullable();
            $table->decimal('profit', 14, 2)->nullable();
            $table->decimal('owner_cut', 14, 2)->nullable();
            $table->decimal('carry_out', 14, 2)->default(0); // a loss passed to the next trip
            $table->string('note', 300)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('biz_entries')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'asset_id', 'status']);
        });

        Schema::create('biz_trip_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('trip_id')->constrained('biz_trips')->cascadeOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('biz_parties')->restrictOnDelete(); // null: the asset itself
            $table->string('role', 30);
            $table->decimal('units', 8, 2);
            $table->decimal('amount', 14, 2)->nullable(); // the share at settlement
            $table->timestamps();

            $table->unique(['shop_id', 'trip_id', 'party_id']);
        });

        Schema::create('biz_trip_outputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('trip_id')->constrained('biz_trips')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('biz_items')->restrictOnDelete();
            $table->string('description', 200);
            $table->decimal('quantity', 14, 3);
            $table->decimal('price', 14, 2); // for this trip
            $table->decimal('total', 14, 2);
            $table->string('destination', 10); // stock (the shop's own), sold (to a person: an invoice)
            $table->foreignId('party_id')->nullable()->constrained('biz_parties')->nullOnDelete();
            $table->foreignId('doc_id')->nullable()->constrained('biz_docs')->nullOnDelete();
            $table->foreignId('stock_move_id')->nullable()->constrained('biz_stock_moves')->nullOnDelete();
            $table->foreignId('entry_id')->nullable()->constrained('biz_entries')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('biz_payments', function (Blueprint $table) {
            $table->string('against', 30)->nullable()->after('direction'); // shares_owed, wages_owed; null: documents
        });
        Schema::table('biz_settings', function (Blueprint $table) {
            $table->string('loss_rule', 10)->default('owner'); // a new trip's loss rule
        });
    }

    public function down(): void
    {
        Schema::table('biz_settings', fn (Blueprint $table) => $table->dropColumn('loss_rule'));
        Schema::table('biz_payments', fn (Blueprint $table) => $table->dropColumn('against'));
        Schema::dropIfExists('biz_trip_outputs');
        Schema::dropIfExists('biz_trip_members');
        Schema::dropIfExists('biz_trips');
        Schema::dropIfExists('biz_assets');
    }
};
