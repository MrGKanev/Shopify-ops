<?php

namespace App\Integrations\ShipStation;

use App\Integrations\Exceptions\UnexpectedResponse;
use InvalidArgumentException;

/**
 * ShipStation shipment reads (labels, voids, per-order cost lookups) and carrier rate quotes.
 */
class ShipStationShipmentsClient
{
    public function __construct(private readonly ShipStationTransport $transport) {}

    /** @return list<array<string, mixed>> */
    public function getOrderShipments(string $orderNumber, bool $includeItems = false): array
    {
        $filters = ['orderNumber' => $orderNumber];
        if ($includeItems) {
            $filters['includeShipmentItems'] = 'true';
        }

        return $this->transport->paginate('/shipments', $filters, 'shipments', confirmPages: true);
    }

    /** @return list<array<string, mixed>> */
    public function getOrderCostShipments(int $orderId, int $storeId, string $startDate, string $endDate): array
    {
        $filters = ['orderId' => $orderId, 'storeId' => $storeId];
        $labels = $this->transport->paginate('/shipments', $filters, 'shipments', confirmPages: true);
        $voided = $this->transport->paginate('/shipments', [...$filters, 'voidDateStart' => $this->transport->dayStart($startDate), 'voidDateEnd' => $this->transport->dayEnd($endDate)], 'shipments', confirmPages: true);

        return [...$labels, ...$voided];
    }

    /** @return list<array<string, mixed>> */
    public function fetchShipmentsByDate(string $startDate, string $endDate, ?int $storeId = null): array
    {
        $filters = [
            'shipDateStart' => $this->transport->dayStart($startDate),
            'shipDateEnd' => $this->transport->dayEnd($endDate),
            'sortBy' => 'ShipDate',
            'sortDir' => 'ASC',
        ];

        return $this->paginateForStore($filters, $storeId);
    }

    /** @return list<array<string, mixed>> */
    public function fetchVoidedShipments(string $startDate, string $endDate, ?int $storeId = null): array
    {
        $filters = [
            'voidDateStart' => $this->transport->dayStart($startDate),
            'voidDateEnd' => $this->transport->dayEnd($endDate),
        ];

        return $this->paginateForStore($filters, $storeId);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return list<array<string, mixed>>
     */
    public function getRates(array $request): array
    {
        $response = $this->transport->request()->post('/shipments/getrates', $request);
        $this->transport->checked($response);
        $this->transport->pauseWhenRateLimitIsExhausted($response);
        $data = $response->json();
        if (! is_array($data) || ! array_is_list($data)) {
            throw new UnexpectedResponse('ShipStation returned invalid rates.');
        }
        $rates = [];
        $services = [];
        foreach ($data as $rate) {
            if (! is_array($rate) || ! is_string($rate['serviceCode'] ?? null) || trim($rate['serviceCode']) === '' || isset($services[$rate['serviceCode']])
                || (isset($rate['serviceName']) && ! is_string($rate['serviceName']))
                || ! is_numeric($rate['shipmentCost'] ?? null) || ! is_numeric($rate['otherCost'] ?? null)
                || ! is_finite((float) $rate['shipmentCost']) || ! is_finite((float) $rate['otherCost'])
                || ! is_finite((float) $rate['shipmentCost'] + (float) $rate['otherCost'])
                || (float) $rate['shipmentCost'] < 0 || (float) $rate['otherCost'] < 0) {
                throw new UnexpectedResponse('ShipStation returned an incomplete rate.');
            }
            $services[$rate['serviceCode']] = true;
            $rates[] = $rate;
        }

        return $rates;
    }

    /**
     * Store-scoped scans are capped at 20 pages; account-wide scans are not.
     *
     * @param  array<string, scalar>  $filters
     * @return list<array<string, mixed>>
     */
    private function paginateForStore(array $filters, ?int $storeId): array
    {
        if ($storeId !== null) {
            if ($storeId < 1) {
                throw new InvalidArgumentException('A positive ShipStation store number is required.');
            }
            $filters['storeId'] = $storeId;
        }

        return $this->transport->paginate('/shipments', $filters, 'shipments', confirmPages: true, maximumPages: $storeId === null ? null : 20);
    }
}
