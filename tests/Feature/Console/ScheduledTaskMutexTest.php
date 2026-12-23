<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ScheduledTaskMutexTest extends TestCase
{
    #[TestWith(['health:operational-alerts', '* * * * *', 3])]
    #[TestWith(['health:check', '* * * * *', 3])]
    #[TestWith(['reports:queue-scheduled-reports', '* * * * *', 3])]
    #[TestWith(['reports:email-digest --recover', '*/5 * * * *', 15])]
    #[TestWith(['operations:process-issue-workflows', '*/5 * * * *', 15])]
    #[TestWith(['shipstation:catch-up', '*/15 * * * *', 45])]
    #[TestWith(['reports:email-digest', '0 * * * *', 120])]
    #[TestWith(['operations:detect-anomalies', '10 * * * *', 120])]
    #[TestWith(['backup:monitor', '20 * * * *', 120])]
    public function test_frequent_tasks_use_a_short_overlap_mutex(string $task, string $expression, int $expiresAt): void
    {
        $event = $this->event($task);

        $this->assertSame($expression, $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame($expiresAt, $event->expiresAt);
    }

    #[TestWith(['activitylog:clean'])]
    #[TestWith(['model:prune --model='])]
    #[TestWith(['backup:run --only-db'])]
    #[TestWith(['backup:run'])]
    #[TestWith(['backup:clean'])]
    #[TestWith(['health:check'])]
    #[TestWith(['reports:email-digest'])]
    #[TestWith(['queue:prune-failed --hours=720'])]
    public function test_shared_maintenance_tasks_run_on_one_server(string $task): void
    {
        $this->assertTrue($this->event($task)->onOneServer);
    }

    public function test_failed_jobs_older_than_thirty_days_are_pruned_daily(): void
    {
        $event = $this->event('queue:prune-failed --hours=720');

        $this->assertSame('40 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    /** Finds the one task whose command (without the artisan binary) or name is $task; a trailing "=" matches a prefix. */
    private function event(string $task): Event
    {
        $events = collect(app(Schedule::class)->events())->filter(function (Event $event) use ($task): bool {
            $command = (string) ($event->description ?? '');
            if ($event->command !== null) {
                $command = trim((string) preg_replace("/^.*?'?artisan'?\s+/", '', $event->command));
            }

            return str_ends_with($task, '=') ? str_starts_with($command, $task) : $command === $task;
        });

        $this->assertCount(1, $events, "Expected exactly one scheduled task [{$task}].");

        return $events->first();
    }
}
