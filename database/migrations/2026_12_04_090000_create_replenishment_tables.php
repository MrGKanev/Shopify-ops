<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('name_key', 100);
            $table->unsignedSmallInteger('lead_time_days');
            $table->unsignedSmallInteger('safety_days');
            $table->unsignedSmallInteger('cover_days');
            $table->timestamps();
            $table->unique(['store_id', 'name_key']);
        });

        Schema::create('replenishment_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('sku');
            $table->char('sku_key', 64);
            $table->unsignedInteger('minimum_quantity')->nullable();
            $table->unsignedInteger('case_pack')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->unsignedSmallInteger('safety_days')->nullable();
            $table->unsignedSmallInteger('cover_days')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'sku_key']);
        });

        Schema::create('inbound_stocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('sku');
            $table->unsignedInteger('quantity');
            $table->date('expected_on');
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_stocks');
        Schema::dropIfExists('replenishment_items');
        Schema::dropIfExists('suppliers');
    }
};
