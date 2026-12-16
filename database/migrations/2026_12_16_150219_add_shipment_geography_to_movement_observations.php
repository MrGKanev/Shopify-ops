<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipment_movement_observations', function (Blueprint $table): void {
            $table->string('warehouse_id', 32)->nullable();
            $table->char('destination_country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shipment_movement_observations', function (Blueprint $table): void {
            $table->dropColumn(['warehouse_id', 'destination_country']);
        });
    }
};
