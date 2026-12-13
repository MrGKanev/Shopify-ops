<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_catalog_transitions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mcp_connection_id')->constrained()->cascadeOnDelete();
            $table->string('shop', 100);
            $table->string('product_id', 100);
            $table->string('scope_hash', 64);
            $table->foreignId('before_id')->constrained('mcp_catalog_observations')->cascadeOnDelete();
            $table->foreignId('after_id')->constrained('mcp_catalog_observations')->cascadeOnDelete();
            $table->timestamp('observed_at');
            $table->index(['mcp_connection_id', 'shop', 'product_id', 'scope_hash', 'id'], 'catalog_transition_stream');
            $table->index(['mcp_connection_id', 'shop', 'observed_at', 'id'], 'catalog_transition_feed');
        });
        Schema::create('shipment_movement_transitions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('account_fingerprint', 64);
            $table->string('case_fingerprint', 64);
            $table->string('shipment_id');
            $table->string('order_number');
            $table->string('previous_classification')->nullable();
            $table->string('classification');
            $table->timestamp('observed_at');
            $table->index(['store_id', 'account_fingerprint', 'observed_at', 'id'], 'shipment_transition_feed');
            $table->index(['store_id', 'order_number', 'observed_at'], 'shipment_transition_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_movement_transitions');
        Schema::dropIfExists('mcp_catalog_transitions');
    }
};
