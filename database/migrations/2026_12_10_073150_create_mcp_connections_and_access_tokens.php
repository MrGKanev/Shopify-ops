<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('token_hash', 64)->unique();
            $table->boolean('can_write')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mcp_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('account', 100)->nullable();
            $table->boolean('allow_writes')->default(false);
            $table->text('credentials')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_connections');
        Schema::dropIfExists('mcp_access_tokens');
    }
};
