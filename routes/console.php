<?php

use App\Application\Health\CheckOperationalAlerts;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Spatie\Health\Models\HealthCheckResultHistoryItem;
use Spatie\ScheduleMonitor\Models\MonitoredScheduledTaskLogItem;

/*
 * withoutOverlapping() defaults to a 24-hour mutex, so a crashed run of a frequent task would block it for a day:
 * frequent tasks pass an expiry (minutes) of about two to three times their interval.
 */

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('activitylog:clean')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
Schedule::command('auth:clear-resets')->hourly();
Schedule::call(function (): void {
    app(CheckOperationalAlerts::class)->handle();
})
    ->name('health:operational-alerts')
    ->everyMinute()
    ->withoutOverlapping(3)
    ->onOneServer();
Schedule::command('health:schedule-check-heartbeat')->everyMinute();
Schedule::command('health:queue-check-heartbeat')->everyMinute();
Schedule::command('health:check')->everyMinute()->withoutOverlapping(3)->onOneServer();
Schedule::command('model:prune', ['--model' => [HealthCheckResultHistoryItem::class, MonitoredScheduledTaskLogItem::class]])->dailyAt('02:45')->onOneServer();
Schedule::command('backup:run', ['--only-db'])->dailyAt('01:15')->withoutOverlapping()->onOneServer();
Schedule::command('backup:run')->weeklyOn(0, '01:45')->withoutOverlapping()->onOneServer();
Schedule::command('backup:monitor')->hourlyAt(20)->withoutOverlapping(120);
Schedule::command('backup:clean')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
Schedule::command('queue:prune-failed', ['--hours' => 720])->dailyAt('03:40')->withoutOverlapping()->onOneServer();
Schedule::command('claims:prune-orphan-files --force')->weeklyOn(0, '04:00')->withoutOverlapping()->onOneServer();
Schedule::command('backup:verify-latest')->weeklyOn(0, '03:00')->withoutOverlapping()->onOneServer();
// Runs hourly and queues each store's digest when it is 08:xx in the shop timezone (SendReportDigest::SEND_HOUR).
Schedule::command('reports:email-digest')->hourly()->withoutOverlapping(120)->onOneServer();
Schedule::command('reports:email-digest --recover')->everyFiveMinutes()->withoutOverlapping(15)->onOneServer();
Schedule::command('reports:queue-scheduled-reports')->everyMinute()->withoutOverlapping(3)->onOneServer();
Schedule::command('operations:process-issue-workflows')->everyFiveMinutes()->withoutOverlapping(15)->onOneServer();
Schedule::command('operations:detect-anomalies')->hourlyAt(10)->withoutOverlapping(120)->onOneServer();
Schedule::command('operations:detect-delivery-exceptions')->dailyAt('07:10')->withoutOverlapping()->onOneServer();

if (config('queue.default') === 'redis') {
    Schedule::command('horizon:snapshot')->everyFiveMinutes();
}

Schedule::command('shipstation:catch-up')->everyFifteenMinutes()->withoutOverlapping(45)->onOneServer();

Schedule::command('mcp:refresh-archive --isolated')->hourlyAt(25)->withoutOverlapping(120)->onOneServer();
Schedule::command('ops:prune-data --force')->dailyAt('03:15')->withoutOverlapping()->onOneServer();

Schedule::command('mcp:refresh-archive --prune --force')->dailyAt('04:20')->withoutOverlapping()->onOneServer();

Schedule::command('ops:refresh-local-rollups --isolated')->dailyAt('05:10')->withoutOverlapping()->onOneServer();
