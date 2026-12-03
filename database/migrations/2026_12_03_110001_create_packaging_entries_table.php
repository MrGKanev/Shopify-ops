<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packaging_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('packaging_material_id')->constrained()->cascadeOnDelete();
            $table->string('location', 80);
            $table->string('type', 12);
            $table->integer('quantity');
            $table->unsignedInteger('counted_quantity')->nullable();
            $table->date('occurred_on');
            $table->string('note', 255)->nullable();
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('packaging_entries')->cascadeOnDelete();
            $table->uuid('submission_key')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['store_id', 'submission_key']);
            $table->index(['packaging_material_id', 'location']);
            $table->index(['store_id', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packaging_entries');
    }
};
