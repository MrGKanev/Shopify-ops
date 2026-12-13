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
        Schema::create('mcp_catalog_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_connection_id')->constrained()->cascadeOnDelete();
            $table->string('shop', 100);
            $table->string('product_id', 100);
            $table->string('scope_hash', 64);
            $table->string('version_hash', 64);
            $table->longText('summary');
            $table->timestamp('first_observed_at');
            $table->timestamp('observed_at');
            $table->unique(['mcp_connection_id', 'shop', 'product_id', 'scope_hash', 'version_hash'], 'catalog_observation_version');
            $table->index(['mcp_connection_id', 'shop', 'product_id', 'observed_at'], 'catalog_observation_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mcp_catalog_observations');
    }
};
