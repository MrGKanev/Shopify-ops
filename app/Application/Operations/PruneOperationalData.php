<?php

namespace App\Application\Operations;

use App\Application\Orders\RecordOrderObservation;
use App\Models\LoginAttempt;
use App\Models\NotificationDelivery;
use App\Models\ReportRun;
use App\Models\RunLog;
use App\Models\ShipStationEvent;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Removes operational history that is no longer needed and strips customer data from old webhook payloads
 * and stored report results.
 *
 * Webhook events keep their row (topic, status, timestamps) so delivery history stays auditable;
 * only the payload, which holds names, emails, addresses and phone numbers, is cleared.
 *
 * Finished ShipStation events are deleted once processed; shipment checks behind an active issue are re-queued
 * by every monitoring reconcile, which refreshes their processed_at, so they stay inside the window.
 */
class PruneOperationalData
{
    public function __construct(private readonly RecordOrderObservation $observations) {}

    /**
     * @param  array{webhook_payload_days: int, login_attempt_days: int, notification_delivery_days: int, run_log_days: int, report_run_days: int, shipstation_event_days: int}  $retentionDays
     * @return array{webhook_payloads: int, login_attempts: int, notification_deliveries: int, run_logs: int, report_runs: int, shipstation_events: int}
     */
    public function handle(array $retentionDays, bool $dryRun = false): array
    {
        $queries = [
            'webhook_payloads' => WebhookEvent::query()
                ->whereNull('payload_pruned_at')
                ->where('occurred_at', '<', now()->subDays($retentionDays['webhook_payload_days'])),
            'login_attempts' => LoginAttempt::query()
                ->where('updated_at', '<', now()->subDays($retentionDays['login_attempt_days']))
                ->where(fn (Builder $query) => $query->whereNull('banned_until')->orWhere('banned_until', '<', now())),
            'notification_deliveries' => NotificationDelivery::query()
                ->where('created_at', '<', now()->subDays($retentionDays['notification_delivery_days'])),
            'run_logs' => RunLog::query()
                ->where('created_at', '<', now()->subDays($retentionDays['run_log_days'])),
            'report_runs' => ReportRun::query()
                ->where('created_at', '<', now()->subDays($retentionDays['report_run_days'])),
            'shipstation_events' => ShipStationEvent::query()
                ->whereIn('status', ['processed', 'skipped'])
                ->where('processed_at', '<', now()->subDays($retentionDays['shipstation_event_days'])),
        ];

        if ($dryRun) {
            return array_map(fn (Builder $query): int => $query->count(), $queries);
        }

        foreach ((clone $queries['webhook_payloads'])->where('topic', 'like', 'orders/%')->lazyById() as $event) {
            $this->observations->webhook($event);
        }

        return [
            'webhook_payloads' => $queries['webhook_payloads']->update([
                'payload' => (new WebhookEvent)->forceFill(['payload' => []])->getAttributes()['payload'],
                'payload_pruned_at' => now(),
            ]),
            'login_attempts' => $queries['login_attempts']->delete(),
            'notification_deliveries' => $queries['notification_deliveries']->delete(),
            'run_logs' => $queries['run_logs']->delete(),
            'report_runs' => $queries['report_runs']->delete(),
            'shipstation_events' => $queries['shipstation_events']->delete(),
        ];
    }
}
