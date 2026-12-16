<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipment_movement_observations', function (Blueprint $table): void {
            $table->string('service_code', 100)->nullable();
            $table->dateTime('label_created_at')->nullable();
            $table->dateTime('first_scan_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shipment_movement_observations', function (Blueprint $table): void {
            $table->dropColumn(['service_code', 'label_created_at', 'first_scan_at', 'delivered_at']);
        });
    }
};
