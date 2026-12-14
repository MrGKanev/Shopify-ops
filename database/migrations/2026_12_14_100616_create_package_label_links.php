<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_label_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('declaration_id')->constrained('shipment_weight_declarations')->cascadeOnDelete();
            $table->foreignId('measurement_id')->constrained('package_measurements')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label_tracking_hash', 64);
            $table->timestamp('confirmed_at');
            $table->index(['declaration_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_label_links');
    }
};
