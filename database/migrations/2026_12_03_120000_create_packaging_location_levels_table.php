<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packaging_location_levels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('packaging_material_id')->constrained()->cascadeOnDelete();
            $table->string('location', 80);
            $table->unsignedInteger('low_stock_threshold')->nullable();
            $table->unsignedInteger('reorder_target')->nullable();
            $table->timestamps();
            $table->unique(['packaging_material_id', 'location']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packaging_location_levels');
    }
};
