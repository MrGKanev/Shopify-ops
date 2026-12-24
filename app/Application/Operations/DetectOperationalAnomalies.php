<?php

namespace App\Application\Operations;

use App\Enums\ReportRunStatus;
use App\Models\ReportSchedule;
use App\Models\Store;

class DetectOperationalAnomalies
{
    public function __construct(private readonly RaiseOperationalIssue $issues) {}

    public function handle(Store $store): int
    {
        $triggeredFingerprints = [];
        $scheduledAuditState = $this->scheduledAuditState($store);

        foreach ($this->signals($store, $scheduledAuditState === 'overdue') as $signal) {
            if ($signal['current'] < $signal['minimum'] || ($signal['baseline'] > 0 && $signal['current'] < $signal['baseline'] * $signal['multiplier'])) {
                continue;
            }

            $fingerprint = RaiseOperationalIssue::fingerprint('anomaly_detection', $signal['key']);
            $triggeredFingerprints[] = $fingerprint;
            $this->issues->handle($store, [
                'source_tool' => 'anomaly_detection',
                'fingerprint' => $fingerprint,
                'title' => $signal['title'],
                'reference' => $signal['key'],
                'priority' => $signal['priority'],
                'payload' => [
                    'current' => $signal['current'],
                    'baseline_average' => round($signal['baseline'], 2),
                    'window' => $signal['window'],
                    'detected_at' => now()->toIso8601String(),
                ],
            ]);
        }

        $preservedFingerprints = $scheduledAuditState === 'waiting'
            ? [RaiseOperationalIssue::fingerprint('anomaly_detection', 'scheduled_audit_stale')]
            : [];

        $this->issues->resolveStale($store, 'anomaly_detection', [...$triggeredFingerprints, ...$preservedFingerprints]);

        return count($triggeredFingerprints);
    }

    /**
     * @return list<array{key:string,title:string,priority:string,current:int,baseline:float,minimum:int,multiplier:float,window:string}>
     */
    private function signals(Store $store, bool $scheduledAuditIsOverdue): array
    {
        $hourAgo = now()->subHour();
        $dayAgo = now()->subDay();
        $eightDaysAgo = now()->subDays(8);

        return [
            [
                'key' => 'scheduled_audit_stale',
                'title' => 'Scheduled audit has not completed',
                'priority' => 'high',
                'current' => $scheduledAuditIsOverdue ? 1 : 0,
                'baseline' => 0.0,
                'minimum' => 1,
                'multiplier' => 1.0,
                'window' => 'since scheduled run',
            ],
            [
                'key' => 'webhook_failures',
                'title' => 'Unusual spike in failed webhooks',
                'priority' => 'high',
                'current' => $store->webhookEvents()->where('status', 'failed')->where('occurred_at', '>=', $hourAgo)->count(),
                'baseline' => $store->webhookEvents()->where('status', 'failed')->whereBetween('occurred_at', [now()->subHours(25), $hourAgo])->count() / 24,
                'minimum' => 3,
                'multiplier' => 3.0,
                'window' => '1 hour',
            ],
            [
                'key' => 'audit_failures',
                'title' => 'Unusual spike in failed audits',
                'priority' => 'urgent',
                'current' => $store->runLogs()->where('status', 'error')->where('created_at', '>=', $dayAgo)->count(),
                'baseline' => $store->runLogs()->where('status', 'error')->whereBetween('created_at', [$eightDaysAgo, $dayAgo])->count() / 7,
                'minimum' => 2,
                'multiplier' => 2.5,
                'window' => '24 hours',
            ],
            [
                'key' => 'new_issues',
                'title' => 'Unusual spike in new operational issues',
                'priority' => 'high',
                'current' => $store->operationalIssues()->where('source_tool', '!=', 'anomaly_detection')->where('created_at', '>=', $dayAgo)->count(),
                'baseline' => $store->operationalIssues()->where('source_tool', '!=', 'anomaly_detection')->whereBetween('created_at', [$eightDaysAgo, $dayAgo])->count() / 7,
                'minimum' => 5,
                'multiplier' => 2.0,
                'window' => '24 hours',
            ],
        ];
    }

    /**
     * The state of the store's automatic core audits: "overdue" once a due run_audit schedule has not
     * produced a completed run within an hour, "waiting" while its latest occurrence is still on time.
     */
    private function scheduledAuditState(Store $store): string
    {
        if ($store->missingShopifyCredentials() || $store->missingShipStationCredentials()) {
            return 'disabled';
        }

        $states = $store->reportSchedules()->where('tool', 'run_audit')->where('enabled', true)->get()
            ->map(fn (ReportSchedule $schedule): string => $this->scheduleState($schedule));

        foreach (['overdue', 'waiting', 'completed'] as $state) {
            if ($states->contains($state)) {
                return $state;
            }
        }

        return 'disabled';
    }

    private function scheduleState(ReportSchedule $schedule): string
    {
        $graceStart = now()->subHour();
        if ($schedule->next_run_at !== null && $schedule->next_run_at->lte($graceStart)) {
            return 'overdue';
        }

        $latest = $schedule->runs()->whereNotNull('scheduled_for')->latest('id')->first();
        if ($latest === null || $latest->status === ReportRunStatus::Completed) {
            return $latest === null ? 'waiting' : 'completed';
        }

        return $latest->isPending() && $latest->scheduled_for?->gt($graceStart) ? 'waiting' : 'overdue';
    }
}
