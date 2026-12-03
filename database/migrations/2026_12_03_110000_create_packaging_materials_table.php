<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packaging_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('name_key', 120);
            $table->string('unit', 24)->default('pcs');
            $table->unsignedInteger('low_stock_threshold')->nullable();
            $table->unsignedInteger('reorder_target')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['store_id', 'name_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packaging_materials');
    }
};
