<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a store cascades to suppliers, replenishment items and warehouse receipts, but on MySQL the
 * restrictive supplier_id key and the self-referencing reverses_id key (no action) stopped that cascade.
 * Suppliers can only be removed in the app once they have no SKUs, so cascading supplier_id only affects store
 * deletion. A rule's escalation user leaving now clears the escalation target instead of deleting the rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replenishment_items', function (Blueprint $table): void {
            $table->dropForeign(['supplier_id']);
            $table->foreign('supplier_id')->references('id')->on('suppliers')->cascadeOnDelete();
        });

        Schema::table('warehouse_receipts', function (Blueprint $table): void {
            $table->dropForeign(['reverses_id']);
            $table->foreign('reverses_id')->references('id')->on('warehouse_receipts')->cascadeOnDelete();
        });

        Schema::table('issue_workflow_rules', function (Blueprint $table): void {
            $table->dropForeign(['escalation_user_id']);
        });
        Schema::table('issue_workflow_rules', function (Blueprint $table): void {
            $table->unsignedBigInteger('escalation_user_id')->nullable()->change();
            $table->foreign('escalation_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('issue_workflow_rules', function (Blueprint $table): void {
            $table->dropForeign(['escalation_user_id']);
        });
        Schema::table('issue_workflow_rules', function (Blueprint $table): void {
            $table->unsignedBigInteger('escalation_user_id')->nullable(false)->change();
            $table->foreign('escalation_user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('warehouse_receipts', function (Blueprint $table): void {
            $table->dropForeign(['reverses_id']);
            $table->foreign('reverses_id')->references('id')->on('warehouse_receipts');
        });

        Schema::table('replenishment_items', function (Blueprint $table): void {
            $table->dropForeign(['supplier_id']);
            $table->foreign('supplier_id')->references('id')->on('suppliers')->restrictOnDelete();
        });
    }
};
