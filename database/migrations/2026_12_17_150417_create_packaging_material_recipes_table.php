<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packaging_material_recipes', function (Blueprint $table): void {
            $table->foreignId('packaging_material_id')->constrained()->cascadeOnDelete();
            $table->string('package_type', 80);
            $table->unsignedInteger('quantity');
            $table->primary(['packaging_material_id', 'package_type'], 'packaging_material_recipes_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packaging_material_recipes');
    }
};
