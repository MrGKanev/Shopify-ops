<?php

namespace App\Application\Notifications;

use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\RunOperationalDigest;
use App\Enums\ReportRunStatus;
use App\Jobs\BuildOperationalDigestEmail;
use App\Jobs\DeliverReportDigest;
use App\Jobs\RunQueuedReport;
use App\Models\ReportDigestDelivery;
use App\Models\ReportDigestExecution;
use App\Models\ReportRun;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReportDigestOutbox
{
    private const RETRY_MINUTES = 10;

    public function __construct(private readonly ReportNotifier $notifier, private readonly QueuedReportRunner $reports) {}

    /**
     * Claims and prepares the store's digest for the calendar day that starts at $dayStart. Pass the midnight of the
     * shop-local day: its date is the day key, and the run window is converted to the application timezone.
     */
    public function create(Store $store, CarbonImmutable $dayStart): ?ReportDigestExecution
    {
        return DB::transaction(function () use ($store, $dayStart): ?ReportDigestExecution {
            $day = $dayStart->toDateString();
            $windowStart = $dayStart->setTimezone((string) config('app.timezone'));
            if (! $store->claimReportDigest($day)) {
                return null;
            }

            $store->refresh();
            $execution = ReportDigestExecution::query()->where('store_id', $store->id)->where('day', $day)->lockForUpdate()->first();
            if ($execution !== null && $execution->status !== 'empty') {
                return null;
            }

            $sections = [];
            foreach (array_keys($store->email_rules->rules) as $tool) {
                if ($tool === 'operational_digest') {
                    continue;
                }

                $run = $store->runLogs()->where('tool', $tool)->where('status', '!=', 'error')->whereNull('meta->report_schedule_id')
                    ->where('created_at', '>=', $windowStart)->where('created_at', '<', $dayStart->addDay()->setTimezone((string) config('app.timezone')))->latest('id')->first();
                if ($run !== null) {
                    $sections[] = ['tool' => $tool, 'rows' => (int) $run->rows_found];
                }
            }

            $run = null;
            if ($this->notifier->hasDigestRule($store, 'operational_digest') && ! $store->reportSchedules()->where('tool', 'operational_digest')->exists()) {
                $run = $execution?->reportRun;
                if ($run?->status !== ReportRunStatus::Completed) {
                    $end = CarbonImmutable::now($store->shopTimezone());
                    $policy = $store->operationalDigestPolicy();
                    $start = $end->subDays($policy['lookback_days'] - 1)->toDateString();
                    $run = $this->reports->createRun($store, 'operational_digest', RunOperationalDigest::class, [$start, $end->toDateString(), $policy['sla_days']], $start, $end->toDateString());
                }
            } elseif ($this->notifier->digestRecipients($store, $sections) === []) {
                $store->releaseReportDigest($day);

                return null;
            }

            $execution ??= new ReportDigestExecution(['store_id' => $store->id, 'day' => $day]);
            $execution->fill(['report_run_id' => $run?->id, 'revision' => ($execution->revision ?? 0) + 1, 'status' => 'pending', 'sections' => $sections, 'retry_at' => null])->save();

            return $execution;
        });
    }

    public function pending(Store $store, string $day): ?ReportDigestExecution
    {
        return $this->due(ReportDigestExecution::query()->where('store_id', $store->id)->where('day', $day))->first();
    }

    /**
     * Queues the preparation of a pending execution. A report that still has to run gets its own RunQueuedReport
     * job (with its own timeout) chained before the email build, so the build never runs the report inline. If
     * the report job dies, the chain stops and recovery dispatches the build again once retry_at has passed.
     */
    public function dispatch(ReportDigestExecution $execution): void
    {
        if ($execution->report_run_id === null) {
            $this->build($execution->id, $execution->revision, null);

            return;
        }

        if ($this->due(ReportDigestExecution::query()->whereKey($execution->id)->where('revision', $execution->revision))
            ->update(['retry_at' => now()->addMinutes(self::RETRY_MINUTES)]) !== 1) {
            return;
        }

        $build = new BuildOperationalDigestEmail($execution->store_id, $execution->report_run_id, digestExecutionId: $execution->id, digestRevision: $execution->revision);
        if (ReportRun::query()->whereKey($execution->report_run_id)->where('status', ReportRunStatus::Queued)->exists()) {
            Bus::chain([new RunQueuedReport($execution->report_run_id), $build])->dispatch();

            return;
        }

        dispatch($build);
    }

    public function build(int $executionId, int $revision, ?int $reportRunId): void
    {
        $execution = ReportDigestExecution::query()->with(['store', 'reportRun'])->find($executionId);
        $store = $execution?->store;
        if ($execution === null || $store === null || $execution->status !== 'pending' || $execution->revision !== $revision || $execution->report_run_id !== $reportRunId) {
            return;
        }

        $run = $execution->reportRun;
        $sections = $execution->sections;
        if ($run !== null && $this->notifier->hasDigestRule($store, 'operational_digest')) {
            if ($run->status === ReportRunStatus::Queued) {
                return;
            }
            if ($run->refresh()->status === ReportRunStatus::Running) {
                ReportRun::query()->whereKey($run->id)->where('status', ReportRunStatus::Running)->where('started_at', '<=', now()->subMinutes(self::RETRY_MINUTES))
                    ->update(['status' => ReportRunStatus::Failed, 'finished_at' => now()]);
                if ($run->refresh()->status === ReportRunStatus::Running) {
                    return;
                }
            }
            $result = $run->result();
            if ($result !== null) {
                $sections[] = ['tool' => 'operational_digest', 'rows' => count($result->rows), 'summary' => $result->meta, 'snapshot_url' => route('saved-reports.show', $run->id)];
            }
        } elseif ($run !== null) {
            ReportRun::query()->whereKey($run->id)->where('status', ReportRunStatus::Queued)->update(['status' => ReportRunStatus::Failed, 'finished_at' => now()]);
        }

        DB::transaction(function () use ($execution, $revision, $reportRunId, $sections): void {
            $store = Store::query()->lockForUpdate()->find($execution->store_id);
            $current = ReportDigestExecution::query()->lockForUpdate()->find($execution->id);
            if ($store === null || $current === null || $current->status !== 'pending' || $current->revision !== $revision || $current->report_run_id !== $reportRunId) {
                return;
            }

            $recipients = $this->notifier->digestRecipients($store, $sections);
            foreach ($recipients as $recipient => $matched) {
                ReportDigestDelivery::query()->create([
                    'report_digest_execution_id' => $current->id, 'recipient_key' => hash('sha256', $recipient),
                    'recipient' => $recipient, 'sections' => $matched, 'status' => 'pending',
                ]);
            }
            $current->update(['status' => $recipients === [] ? 'empty' : 'prepared', 'retry_at' => null]);
            if ($recipients === []) {
                $store->releaseReportDigest($current->day);
            }
        });

        $this->dispatchDeliveries($executionId);
    }

    public function recover(): void
    {
        ReportDigestDelivery::query()->where('status', 'sending')->where('started_at', '<=', now()->subMinutes(self::RETRY_MINUTES))
            ->update(['status' => 'ambiguous']);
        $this->due(ReportDigestExecution::query())->eachById(function (ReportDigestExecution $execution): void {
            try {
                $this->dispatch($execution);
            } catch (Throwable $exception) {
                Log::warning('Report digest preparation could not be dispatched.', ['execution_id' => $execution->id, 'exception_type' => $exception::class]);
            }
        });

        $this->dispatchDeliveries();
    }

    public function buildFailed(int $executionId, int $revision, int $reportRunId): void
    {
        $execution = ReportDigestExecution::query()->find($executionId);
        if ($execution === null) {
            return;
        }

        DB::transaction(function () use ($execution, $revision, $reportRunId): void {
            $store = Store::query()->lockForUpdate()->find($execution->store_id);
            $current = ReportDigestExecution::query()->lockForUpdate()->find($execution->id);
            if ($store === null || $current === null || $current->status !== 'pending' || $current->revision !== $revision || $current->report_run_id !== $reportRunId) {
                return;
            }

            // Preserve the saved result and remaining sections for recovery.
            ReportRun::query()->whereKey($reportRunId)->where('status', ReportRunStatus::Running)->update(['status' => ReportRunStatus::Failed, 'finished_at' => now()]);
            if ($current->sections === [] && $current->reportRun?->status === ReportRunStatus::Failed) {
                $current->update(['status' => 'empty', 'retry_at' => null]);
                $store->releaseReportDigest($current->day);

                return;
            }

            $current->update(['retry_at' => now()]);
        });
    }

    private function dispatchDeliveries(?int $executionId = null): void
    {
        $this->due(ReportDigestDelivery::query())->when($executionId !== null, fn ($query) => $query->where('report_digest_execution_id', $executionId))
            ->eachById(function (ReportDigestDelivery $delivery): void {
                if ($this->due(ReportDigestDelivery::query()->whereKey($delivery->id))
                    ->update(['retry_at' => now()->addMinutes(self::RETRY_MINUTES)]) !== 1) {
                    return;
                }

                try {
                    DeliverReportDigest::dispatch($delivery->id);
                } catch (Throwable $exception) {
                    Log::warning('Report digest delivery could not be dispatched or processed.', ['delivery_id' => $delivery->id, 'exception_type' => $exception::class]);
                }
            });
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function due(Builder $query): Builder
    {
        return $query->where('status', 'pending')->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()));
    }
}
