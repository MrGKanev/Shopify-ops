<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_operations_daily_rollups', function (Blueprint $table): void {
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('account_fingerprint', 64);
            $table->string('timezone', 64);
            $table->date('day');
            $table->json('metrics');
            $table->timestamp('calculated_at');
            $table->primary(['store_id', 'account_fingerprint', 'timezone', 'day'], 'local_operations_rollup_identity');
        });
        Schema::create('shipment_daily_checks', function (Blueprint $table): void {
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('account_fingerprint', 64);
            $table->string('identity', 64);
            $table->date('day');
            $table->string('timezone', 64);
            $table->string('classification');
            $table->timestamp('checked_at');
            $table->unique(['store_id', 'account_fingerprint', 'timezone', 'day', 'identity'], 'shipment_daily_check_identity');
        });
        Schema::table('shipment_weight_declarations', function (Blueprint $table) {
            $table->timestamp('first_observed_at')->nullable();
            $table->index(['store_id', 'account_fingerprint', 'first_observed_at'], 'shipment_weight_declaration_cohort');
        });
        DB::table('shipment_weight_declarations')->update(['first_observed_at' => DB::raw('observed_at')]);
    }

    public function down(): void
    {
        Schema::table('shipment_weight_declarations', function (Blueprint $table) {
            $table->dropIndex('shipment_weight_declaration_cohort');
            $table->dropColumn('first_observed_at');
        });
        Schema::dropIfExists('shipment_daily_checks');
        Schema::dropIfExists('local_operations_daily_rollups');
    }
};
