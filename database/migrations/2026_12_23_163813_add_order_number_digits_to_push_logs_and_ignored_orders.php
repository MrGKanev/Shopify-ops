<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['push_logs', 'ignored_orders'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->string('order_number_digits', 64)->default('')->after('order_number');
                $blueprint->index(['store_id', 'order_number_digits'], $table.'_store_digits_index');
            });

            DB::table($table)->select(['id', 'order_number'])->orderBy('id')->chunkById(500, function ($rows) use ($table): void {
                foreach ($rows as $row) {
                    $digits = substr(preg_replace('/\D+/', '', (string) $row->order_number) ?? '', 0, 64);
                    if ($digits !== '') {
                        DB::table($table)->where('id', $row->id)->update(['order_number_digits' => $digits]);
                    }
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['push_logs', 'ignored_orders'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->dropIndex($table.'_store_digits_index');
                $blueprint->dropColumn('order_number_digits');
            });
        }
    }
};
