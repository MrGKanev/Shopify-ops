<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_catalog_variant_keys', function (Blueprint $table) {
            $table->foreignId('observation_id')->constrained('mcp_catalog_observations')->cascadeOnDelete();
            $table->string('variant_id', 80);
            $table->string('sku', 255)->nullable()->index();
            $table->primary(['observation_id', 'variant_id']);
            $table->index('variant_id');
        });
        Schema::create('mcp_klaviyo_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_connection_id')->constrained()->cascadeOnDelete();
            $table->string('authorization_id', 36);
            $table->string('tool', 40);
            $table->string('scope_hash', 64);
            $table->string('version_hash', 64);
            $table->longText('summary');
            $table->timestamp('first_observed_at');
            $table->timestamp('observed_at')->index();
            $table->unique(['mcp_connection_id', 'authorization_id', 'tool', 'scope_hash', 'version_hash'], 'klaviyo_observation_version');
        });
        Schema::table('mcp_catalog_observations', function (Blueprint $table) {
            $table->index('observed_at');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_catalog_observations', function (Blueprint $table) {
            $table->dropIndex(['observed_at']);
        });
        Schema::dropIfExists('mcp_klaviyo_observations');
        Schema::dropIfExists('mcp_catalog_variant_keys');
    }
};
