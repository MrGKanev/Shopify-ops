<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_reconciliation_reviews', function (Blueprint $table): void {
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('reviewed_at');
            $table->primary(['store_id', 'fingerprint'], 'sales_reconciliation_reviews_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_reconciliation_reviews');
    }
};
