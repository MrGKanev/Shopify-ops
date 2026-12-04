<?php

namespace App\Application\Orders;

use App\Domain\Orders\PackageDimensionsCheck;
use App\Integrations\ShipStation\ShipStationClientFactory;
use App\Models\Store;
use Carbon\CarbonImmutable;
use LogicException;

class ListOrdersMissingDimensions
{
    public function __construct(private readonly ShipStationClientFactory $clients, private readonly PackageDimensionsCheck $check) {}

    /**
     * Read-only. Checks every open (awaiting shipment or on hold) ShipStation order of the store, oldest first within each status.
     * The client throws when the orders cannot be read completely, so a returned list always covers all of them.
     *
     * @return array{rows: list<array{number: string, id: string, status: string, problems: array<string, 'missing'|'zero'|'invalid'>}>, checked: int, read_at: string}
     */
    public function handle(Store $store): array
    {
        $client = $this->clients->forStore($store);
        $storeNumber = ShipStationIdentifier::positiveInt((string) $store->store_number);
        if ($client === null || $storeNumber === null) {
            throw new LogicException('ShipStation is not configured for this store.');
        }
        $orders = $client->fetchBacklogOrders($storeNumber);
        $rows = [];
        foreach ($orders as $order) {
            $problems = $this->check->problems($order['dimensions'] ?? null);
            if ($problems !== []) {
                $rows[] = [
                    'number' => trim((string) ($order['orderNumber'] ?? '')),
                    'id' => (string) ($order['orderId'] ?? ''),
                    'status' => (string) ($order['orderStatus'] ?? ''),
                    'problems' => $problems,
                ];
            }
        }

        return ['rows' => $rows, 'checked' => count($orders), 'read_at' => CarbonImmutable::now()->toIso8601String()];
    }
}
