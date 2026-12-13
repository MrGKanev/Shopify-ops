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
        Schema::create('order_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('order_number', 100);
            $table->string('shopify_id', 32);
            $table->string('source', 40);
            $table->string('source_key', 64);
            $table->timestamp('first_observed_at');
            $table->timestamp('observed_at');
            $table->longText('summary');
            $table->unique(['store_id', 'source', 'source_key']);
            $table->index(['store_id', 'order_number', 'observed_at', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_observations');
    }
};
