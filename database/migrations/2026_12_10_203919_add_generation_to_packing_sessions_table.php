<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing_sessions', function (Blueprint $table): void {
            $table->unsignedInteger('generation')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('packing_sessions', function (Blueprint $table): void {
            $table->dropColumn('generation');
        });
    }
};
