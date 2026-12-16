<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_measurements', function (Blueprint $table) {
            $table->string('label_tracking_hash', 64)->nullable()->index();
        });
        Schema::table('shipping_billing_entries', function (Blueprint $table) {
            $table->json('weight_evidence')->nullable();
        });
        Schema::create('shipment_weight_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('account_fingerprint', 64);
            $table->string('shipment_id', 32);
            $table->string('order_id', 32);
            $table->string('order_number', 100);
            $table->string('label_tracking_hash', 64)->nullable();
            $table->string('carrier', 80)->nullable();
            $table->json('weight')->nullable();
            $table->unsignedSmallInteger('package_count')->nullable();
            $table->timestamp('observed_at');
            $table->unique(['store_id', 'account_fingerprint', 'shipment_id'], 'shipment_weight_declaration_identity');
            $table->index(['store_id', 'account_fingerprint', 'order_number', 'id'], 'shipment_weight_declaration_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_weight_declarations');
        Schema::table('shipping_billing_entries', function (Blueprint $table) {
            $table->dropColumn('weight_evidence');
        });
        Schema::table('package_measurements', function (Blueprint $table) {
            $table->dropIndex(['label_tracking_hash']);
            $table->dropColumn('label_tracking_hash');
        });
    }
};
