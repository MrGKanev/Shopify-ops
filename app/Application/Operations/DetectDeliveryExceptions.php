<?php

namespace App\Application\Operations;

use App\Application\Orders\LoadShopifyDeliveries;
use App\Application\Orders\VerifyShipStationShipmentOwnership;
use App\Domain\Reports\DeliveryExceptionAnalyzer;
use App\Integrations\ShipStation\ShipStationClientFactory;
use App\Models\Store;

class DetectDeliveryExceptions
{
    public function __construct(
        private readonly ShipStationClientFactory $clients,
        private readonly DeliveryExceptionAnalyzer $analyzer,
        private readonly RaiseOperationalIssue $issues,
        private readonly VerifyShipStationShipmentOwnership $ownership,
        private readonly LoadShopifyDeliveries $shopifyDeliveries,
    ) {}

    public function handle(Store $store): int
    {
        if ($store->missingShipStationCredentials()) {
            return 0;
        }

        $storeNumber = $this->ownership->storeId($store);

        $threshold = max(1, min(90, (int) $store->delivery_watch_days));
        $client = $this->clients->forStore($store);
        if ($client === null) {
            return 0;
        }

        $shipments = $client->fetchShipmentsByDate(now()->subDays(max(30, $threshold + 7))->toDateString(), now()->toDateString(), (int) $storeNumber);
        $shipments = $this->ownership->handle($store, $client, $shipments);
        $exceptions = $this->withShopifyDeliveries($store, $this->analyzer->analyze($shipments, $threshold, now()->getTimestamp()));

        $resolvedIssues = $store->operationalIssues()
            ->whereIn('fingerprint', array_column(array_filter($exceptions, fn (array $exception): bool => $exception['resolved']), 'fingerprint'))
            ->get()
            ->keyBy('fingerprint');

        foreach ($exceptions as $exception) {
            if ($exception['resolved']) {
                $issue = $resolvedIssues->get($exception['fingerprint']);
                if ($issue !== null) {
                    $this->issues->resolve($issue);
                }

                continue;
            }

            $this->issues->handle($store, [
                'source_tool' => 'delivery_watch',
                'fingerprint' => $exception['fingerprint'],
                'reference' => $exception['reference'],
                'title' => $exception['title'].' ('.$exception['days'].' days)',
                'priority' => $exception['priority'],
                'payload' => $exception['payload'],
            ], countOncePerDay: true);
        }

        return count(array_filter($exceptions, fn (array $exception): bool => ! $exception['resolved']));
    }

    /**
     * Resolves exceptions whose order and tracking number Shopify reports as delivered.
     *
     * @param  list<array{fingerprint:string,reference:string,title:string,priority:string,days:int,resolved:bool,payload:array<string,mixed>}>  $exceptions
     * @return list<array{fingerprint:string,reference:string,title:string,priority:string,days:int,resolved:bool,payload:array<string,mixed>}>
     */
    private function withShopifyDeliveries(Store $store, array $exceptions): array
    {
        $open = array_filter($exceptions, fn (array $exception): bool => ! $exception['resolved']);

        if ($open === []) {
            return $exceptions;
        }

        $deliveredAt = $this->shopifyDeliveries->handle($store, array_map(fn (array $exception): array => [
            'order_number' => $exception['payload']['order_number'] ?? null,
            'tracking_number' => $exception['payload']['tracking_number'] ?? null,
        ], $open));

        return array_map(function (array $exception) use ($deliveredAt): array {
            $key = LoadShopifyDeliveries::key($exception['payload']['order_number'] ?? null, $exception['payload']['tracking_number'] ?? null);

            if ($key !== null && isset($deliveredAt[$key])) {
                $exception['resolved'] = true;
            }

            return $exception;
        }, $exceptions);
    }
}
