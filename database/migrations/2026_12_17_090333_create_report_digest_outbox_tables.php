<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_digest_executions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('report_run_id')->nullable()->constrained()->nullOnDelete();
            $table->date('day');
            $table->unsignedInteger('revision');
            $table->string('status', 20);
            $table->longText('sections');
            $table->timestamp('retry_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'day']);
            $table->index(['status', 'retry_at']);
        });

        Schema::create('report_digest_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_digest_execution_id')->constrained()->cascadeOnDelete();
            $table->string('recipient_key', 64);
            $table->text('recipient');
            $table->longText('sections');
            $table->string('status', 20);
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamps();
            $table->unique(['report_digest_execution_id', 'recipient_key'], 'report_digest_recipient_unique');
            $table->index(['status', 'retry_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_digest_deliveries');
        Schema::dropIfExists('report_digest_executions');
    }
};
