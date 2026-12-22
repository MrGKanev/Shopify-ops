<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the per-store daily audit setting (stores.scheduled_audit_*) and its audit_jobs queue with a
 * run_audit report schedule, so every scheduled report runs through report_schedules and report_runs.
 *
 * The legacy job ran at the stored time in UTC and covered the last 30 days through today, so the
 * schedule uses UTC, a 31-day lookback and no end offset. Schedules run on behalf of an administrator
 * of the store; a store without one gets a paused schedule that an administrator can take over.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = CarbonImmutable::now('UTC');
        $stores = DB::table('stores')
            ->where('scheduled_audit_enabled', true)
            ->whereNotNull('scheduled_audit_time')
            ->whereNotExists(fn ($query) => $query->from('report_schedules')->whereColumn('report_schedules.store_id', 'stores.id')->where('tool', 'run_audit'))
            ->get(['id', 'scheduled_audit_time']);

        foreach ($stores as $store) {
            $time = substr((string) $store->scheduled_audit_time, 0, 5);
            $ownerId = DB::table('store_user')
                ->join('users', 'users.id', '=', 'store_user.user_id')
                ->where('store_user.store_id', $store->id)
                ->where('users.role', 'admin')
                ->orderBy('users.id')
                ->value('users.id');
            $nextRun = $now->setTimeFromTimeString($time);
            if ($nextRun->lte($now)) {
                $nextRun = $nextRun->addDay();
            }

            DB::table('report_schedules')->insert([
                'store_id' => $store->id,
                'user_id' => $ownerId,
                'name' => 'Run Audit',
                'tool' => 'run_audit',
                'arguments' => Crypt::encryptString('[]'),
                'parameters' => Crypt::encryptString('[]'),
                'uses_date_range' => true,
                'enabled' => $ownerId !== null,
                'frequency' => 'daily',
                'time' => $time,
                'timezone' => 'UTC',
                'weekday' => 1,
                'month_day' => 1,
                'lookback_days' => 31,
                'end_offset_days' => 0,
                'notification_enabled' => false,
                'notification_threshold' => 1,
                'next_run_at' => $ownerId === null ? null : $nextRun->toDateTimeString(),
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
        }

        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['scheduled_audit_enabled', 'scheduled_audit_time']);
        });
        Schema::dropIfExists('audit_jobs');
    }

    public function down(): void
    {
        Schema::create('audit_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('queued');
            $table->date('start_date');
            $table->date('end_date');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error_category')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'created_at']);
        });
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('scheduled_audit_enabled')->default(false);
            $table->time('scheduled_audit_time')->nullable();
        });
    }
};
