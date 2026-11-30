<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Travel eSIMs (docs/ESIM_PLAN.md, step 1): the plans and destinations eSIM Access offers, kept
 * here so pages do not wait on its API. Prices are the wholesale ones, in 1/10,000 of a US dollar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('esim_locations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique(); // "IN", or a region such as "NA-3"
            $table->string('name');
            $table->unsignedTinyInteger('type')->default(1); // 1 one country, 2 several
            $table->json('countries')->nullable(); // for a region: [{code, name}]
            $table->boolean('available')->default(true); // still offered at the last sync
            $table->timestamps();
        });

        Schema::create('esim_packages', function (Blueprint $table) {
            $table->id();
            $table->string('package_code', 40)->unique();
            $table->string('slug', 80)->nullable()->index();
            $table->string('name');
            $table->string('location_code', 30)->index(); // esim_locations.code
            $table->text('location')->nullable(); // every country covered, comma separated
            $table->unsignedBigInteger('price'); // wholesale, 1/10,000 USD
            $table->unsignedBigInteger('retail_price')->nullable(); // eSIM Access's suggested price
            $table->unsignedBigInteger('volume'); // bytes (per day for a daily plan)
            $table->unsignedSmallInteger('duration');
            $table->string('duration_unit', 10)->default('DAY');
            $table->unsignedSmallInteger('unused_valid_time')->nullable(); // days to install it in
            $table->unsignedTinyInteger('data_type')->default(1); // 1 total; 2, 3, 4 a daily amount
            $table->unsignedTinyInteger('active_type')->default(2); // 1 starts at install, 2 at first connection
            $table->unsignedTinyInteger('sms_status')->default(0);
            $table->unsignedTinyInteger('support_topup_type')->default(1); // 1 no, 2 yes, 3 yes by days
            $table->string('speed', 40)->nullable();
            $table->string('ip_export', 10)->nullable();
            $table->string('fup_policy', 60)->nullable();
            $table->json('networks')->nullable(); // [{country, operators: [{name, type}]}]
            $table->boolean('enabled')->default(true); // the admin's switch
            $table->boolean('available')->default(true); // still offered at the last sync
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->index(['location_code', 'available', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esim_packages');
        Schema::dropIfExists('esim_locations');
    }
};
