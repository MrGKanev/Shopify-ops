<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packing_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('order_number');
            $table->string('order_gid');
            $table->string('fingerprint', 64);
            $table->json('lines');
            $table->json('scan_tokens')->nullable();
            $table->string('status', 20)->default('packing');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'order_gid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packing_sessions');
    }
};
