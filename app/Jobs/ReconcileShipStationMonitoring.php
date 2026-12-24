<?php

namespace App\Jobs;

use App\Application\Operations\ManageShipStationMonitoring;
use App\Application\Operations\ReceiveShipStationEvent;
use App\Enums\IssueStatus;
use App\Integrations\ShipStation\ShipStationClientFactory;
use App\Models\Store;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ReconcileShipStationMonitoring implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds before a job that found the store's monitoring lock taken runs again. */
    public const LOCK_RELEASE_DELAY = 30;

    /**
     * Waiting for the store's monitoring lock releases the job back, which counts as an attempt; only real
     * exceptions are limited to three (see maxExceptions) and retryUntil bounds the waiting.
     */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 240;

    public int $uniqueFor = 600;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    /** Lock waits stop being retried an hour after dispatch; the job then fails like any other. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHour();
    }

    public function __construct(public int $storeId) {}

    public function uniqueId(): string
    {
        return (string) $this->storeId;
    }

    public function handle(ManageShipStationMonitoring $monitoring, ShipStationClientFactory $clients, ReceiveShipStationEvent $events): void
    {
        try {
            Cache::lock('shipstation-monitoring:'.$this->storeId, 300)->block(5, function () use ($monitoring, $clients, $events): void {
                $store = Store::find($this->storeId);
                if ($store === null) {
                    return;
                }
                $monitoring->handle($store);
                if (! $store->shipstation_monitoring_enabled || ! $store->shipStationMonitoringCanQueue()) {
                    return;
                }
                $monitoringStart = $store->shipstation_monitoring_checked_at ?? $store->shipstation_monitoring_started_at;
                if ($monitoringStart === null) {
                    return;
                }
                $since = $monitoringStart->copy()->subMinutes(30);
                $scanStarted = now();
                $client = $clients->forStore($store);
                if ($client === null) {
                    return;
                }
                $shipments = $client->recentMonitoringShipments((int) $store->store_number, $since->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s'));
                foreach ($shipments as $shipment) {
                    if (! is_numeric($shipment['shipmentId'] ?? null) || ! is_numeric($shipment['orderId'] ?? null)) {
                        throw new \UnexpectedValueException('ShipStation returned an invalid shipment identity.');
                    }
                    $events->handle($store, 'shipment_check', (string) $shipment['shipmentId'], ['order_id' => (int) $shipment['orderId'], 'shipment_id' => (int) $shipment['shipmentId']], now()->addMinutes(15));
                }
                $store->forceFill(['shipstation_monitoring_checked_at' => $scanStarted])->save();
                $generation = hash('sha256', (string) $store->shipstation_monitoring_token);
                $store->operationalIssues()->where('source_tool', 'shipstation_sync')->whereIn('status', IssueStatus::active())->pluck('payload')
                    ->map(fn (?array $payload): string => ReceiveShipStationEvent::eventKey($generation, 'shipment_check', (string) (int) ($payload['shipment_id'] ?? 0)))
                    ->unique()
                    ->chunk(500)
                    ->each(function (Collection $eventKeys) use ($store, $generation): void {
                        $store->shipStationEvents()
                            ->where('topic', 'shipment_check')
                            ->where('status', 'processed')
                            ->where('generation', $generation)
                            ->whereIn('event_key', $eventKeys->values()->all())
                            ->update(['status' => 'received', 'available_at' => now()]);
                    });
                foreach ($store->shipStationEvents()->whereIn('status', ['received', 'failed'])->where('available_at', '<=', now())->limit(100)->get() as $event) {
                    ProcessShipStationEvent::dispatch($event->id);
                }
            });
        } catch (LockTimeoutException) {
            $this->release(self::LOCK_RELEASE_DELAY);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Store::whereKey($this->storeId)->where('shipstation_monitoring_enabled', true)->update(['shipstation_monitoring_status' => 'failed']);
    }
}
