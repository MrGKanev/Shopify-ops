<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('warehouse_receipts');
            $table->string('reference', 100);
            $table->string('return_gid', 100);
            $table->string('fulfillment_line_gid', 100);
            $table->string('location_gid', 100);
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['store_id', 'reference']);
            $table->index(['store_id', 'return_gid']);
        });
        Schema::create('package_measurements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('packing_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('generation');
            $table->uuid('submission_id');
            $table->unsignedSmallInteger('package_number');
            $table->string('package_type', 80)->nullable();
            foreach (['weight_g', 'length_mm', 'width_mm', 'height_mm'] as $field) {
                $table->unsignedInteger($field);
            }
            $table->timestamps();
            $table->unique(['packing_session_id', 'submission_id'], 'package_measurement_submission');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_measurements');
        Schema::dropIfExists('warehouse_receipts');
    }
};
