<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_archive_checkpoints', function (Blueprint $table): void {
            $table->string('profile_key', 80)->primary();
            $table->foreignId('mcp_connection_id')->constrained()->cascadeOnDelete();
            $table->longText('state');
            $table->unsignedBigInteger('active_attempt_id')->nullable();
            $table->unsignedBigInteger('lease_until')->nullable();
        });
        Schema::create('mcp_archive_refresh_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('profile_key', 80);
            $table->foreign('profile_key')->references('profile_key')->on('mcp_archive_checkpoints')->cascadeOnDelete();
            $table->string('status', 20);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable()->index();
            $table->unsignedInteger('rows_received')->nullable();
            $table->unsignedInteger('rows_archived')->nullable();
            $table->string('failure_category', 80)->nullable();
            $table->index(['profile_key', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_archive_refresh_attempts');
        Schema::dropIfExists('mcp_archive_checkpoints');
    }
};
