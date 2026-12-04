<?php

namespace App\Console\Commands;

use App\Application\Notifications\ReportNotifier;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\RunOperationalDigest;
use App\Jobs\BuildOperationalDigestEmail;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('reports:email-digest')]
#[Description('Queue daily report email digests')]
class SendReportDigest extends Command
{
    public function handle(ReportNotifier $notifier, QueuedReportRunner $reports): int
    {
        Store::whereNotNull('email_rules')->each(function (Store $store) use ($notifier, $reports): void {
            $dayStart = CarbonImmutable::today();
            $today = $dayStart->toDateString();
            if (! $store->claimReportDigest($today)) {
                return;
            }
            try {
                $sections = [];
                foreach ($store->email_rules->rules as $tool => $rule) {
                    if ($tool === 'operational_digest') {
                        continue;
                    }
                    $run = $store->runLogs()->where('tool', $tool)->where('status', '!=', 'error')->whereNull('meta->report_schedule_id')->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayStart->addDay())->latest('id')->first();
                    if ($run !== null) {
                        $sections[] = ['tool' => $tool, 'rows' => (int) $run->rows_found];
                    }
                }
                $run = null;
                if ($notifier->hasDigestRule($store, 'operational_digest') && ! $store->reportSchedules()->where('tool', 'operational_digest')->exists()) {
                    $date = CarbonImmutable::now($store->shopTimezone());
                    $policy = $store->operationalDigestPolicy();
                    $start = $date->subDays($policy['lookback_days'] - 1)->toDateString();
                    $end = $date->toDateString();
                    $run = $reports->createRun($store, 'operational_digest', RunOperationalDigest::class, [$start, $end, $policy['sla_days']], $start, $end);
                }
            } catch (Throwable $exception) {
                $store->releaseReportDigest($today);

                throw $exception;
            }

            if ($run !== null) {
                BuildOperationalDigestEmail::dispatch($store->id, $run->id, $sections, $today);
            } elseif ($notifier->emailDigest($store, $sections) === 0) {
                $store->releaseReportDigest($today);
            }
        });

        return self::SUCCESS;
    }
}
