<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('run_logs', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'run_logs_status_created_index');
            $table->index(['store_id', 'tool', 'created_at'], 'run_logs_store_tool_created_index');
        });

        Schema::table('shipping_billing_entries', function (Blueprint $table): void {
            $table->index(['store_id', 'account_fingerprint', 'posted_at'], 'shipping_billing_posted_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shipping_billing_entries', function (Blueprint $table): void {
            $table->dropIndex('shipping_billing_posted_index');
        });

        Schema::table('run_logs', function (Blueprint $table): void {
            $table->dropIndex('run_logs_store_tool_created_index');
            $table->dropIndex('run_logs_status_created_index');
        });
    }
};
