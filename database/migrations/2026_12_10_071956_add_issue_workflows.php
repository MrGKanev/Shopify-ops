<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_issues', function (Blueprint $table): void {
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->string('waiting_reason', 500)->nullable();
            $table->timestamp('reminder_at')->nullable();
            $table->json('checklist')->nullable();
        });

        Schema::create('issue_workflow_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('source_tool');
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('due_days');
            $table->unsignedSmallInteger('escalation_hours');
            $table->foreignId('escalation_user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['store_id', 'source_tool']);
        });
        Schema::create('issue_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('operational_issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 30);
            $table->text('body')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('duration_seconds')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'kind', 'created_at']);
            $table->index(['operational_issue_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_entries');
        Schema::dropIfExists('issue_workflow_rules');
        Schema::table('operational_issues', function (Blueprint $table): void {
            $table->dropColumn(['opened_at', 'escalated_at', 'waiting_reason', 'reminder_at', 'checklist']);
        });
    }
};
