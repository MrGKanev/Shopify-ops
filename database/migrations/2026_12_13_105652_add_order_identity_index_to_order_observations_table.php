<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('order_observations', function (Blueprint $table) {
            $table->index(['store_id', 'shopify_id', 'observed_at', 'id'], 'order_observations_identity_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_observations', function (Blueprint $table) {
            $table->dropIndex('order_observations_identity_lookup');
        });
    }
};
