<?php

namespace App\Integrations\ShipStation;

use App\Integrations\Exceptions\UnexpectedResponse;

/**
 * ShipStation order reads, order actions (hold, restore, tag) and order creation.
 */
class ShipStationOrdersClient
{
    public function __construct(
        private readonly ShipStationTransport $transport,
        private readonly ShipStationOrderPayload $payloads,
    ) {}

    public function healthCheck(): void
    {
        $payload = $this->transport->get('/orders', ['pageSize' => 1]);
        if (! is_array($payload['orders'] ?? null)) {
            throw new UnexpectedResponse('ShipStation returned an invalid orders collection.');
        }
        $this->transport->items($payload, 'orders');
    }

    /** @return array<string, mixed> */
    public function getOrder(int $orderId): array
    {
        return $this->transport->get('/orders/'.$orderId, []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateOrder(array $payload): array
    {
        return $this->transport->post('/orders/createorder', $payload);
    }

    public function holdOrder(int $orderId, string $holdUntil): void
    {
        $this->transport->confirmedOrderAction('/orders/holduntil', ['orderId' => $orderId, 'holdUntilDate' => $holdUntil]);
    }

    public function restoreOrder(int $orderId): void
    {
        $this->transport->confirmedOrderAction('/orders/restorefromhold', ['orderId' => $orderId]);
    }

    public function addOrderTag(int $orderId, int $tagId): void
    {
        $this->transport->confirmedOrderAction('/orders/addtag', ['orderId' => $orderId, 'tagId' => $tagId]);
    }

    /** @return list<array<string, mixed>> */
    public function findByOrderNumber(string $orderNumber, ?int $shipStationStoreId = null): array
    {
        $filters = ['orderNumber' => $orderNumber];
        if ($shipStationStoreId !== null) {
            $filters['storeId'] = $shipStationStoreId;
        }

        return $this->transport->paginate('/orders', $filters, 'orders', confirmPages: true);
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllOrders(string $startDate, string $endDate): array
    {
        $filters = [
            'createDateStart' => $this->transport->dayStart($startDate),
            'createDateEnd' => $this->transport->dayEnd($endDate),
            'sortBy' => 'OrderDate',
            'sortDir' => 'ASC',
        ];

        return $this->transport->paginate('/orders', $filters, 'orders', confirmPages: true);
    }

    /** @return list<array<string, mixed>> */
    public function fetchAwaitingOrders(): array
    {
        return $this->transport->paginate('/orders', [
            'orderStatus' => 'awaiting_shipment',
            'sortBy' => 'OrderDate',
            'sortDir' => 'ASC',
        ], 'orders', confirmPages: true);
    }

    /** @return list<array<string, mixed>> */
    public function fetchBacklogOrders(int $storeId): array
    {
        $orders = [];
        foreach (['awaiting_shipment', 'on_hold'] as $status) {
            $expectedPages = null;
            $expectedTotal = null;
            $statusCount = 0;
            for ($page = 1; $page <= ($expectedPages ?? 1); $page++) {
                $payload = $this->transport->get('/orders', ['storeId' => $storeId, 'orderStatus' => $status, 'sortBy' => 'OrderDate', 'sortDir' => 'ASC', 'pageSize' => ShipStationTransport::PAGE_SIZE, 'page' => $page]);
                $pages = $payload['pages'] ?? null;
                $total = $payload['total'] ?? null;
                if (! is_int($pages) || $pages < 0 || $pages > 20 || ($payload['page'] ?? null) !== $page || ! is_array($payload['orders'] ?? null)
                    || ! is_int($total) || $total < 0 || ($expectedTotal !== null && $total !== $expectedTotal)
                    || ($pages === 0 && $payload['orders'] !== []) || ($pages > 1 && $payload['orders'] === []) || ($expectedPages !== null && $pages !== $expectedPages)) {
                    throw new UnexpectedResponse('ShipStation could not confirm backlog pagination.');
                }
                $expectedPages = max(1, $pages);
                $expectedTotal = $total;
                foreach ($this->transport->items($payload, 'orders') as $order) {
                    if ((string) ($order['advancedOptions']['storeId'] ?? '') !== (string) $storeId || ($order['orderStatus'] ?? null) !== $status) {
                        throw new UnexpectedResponse('ShipStation returned an unexpected backlog store or status.');
                    }
                    $orders[] = $order;
                    $statusCount++;
                }
            }
            if ($statusCount !== $expectedTotal) {
                throw new UnexpectedResponse('ShipStation returned an incomplete backlog count.');
            }
        }

        return $orders;
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveOrders(): array
    {
        $orders = [];
        foreach (['awaiting_payment', 'awaiting_shipment', 'on_hold'] as $status) {
            array_push($orders, ...$this->transport->paginate('/orders', ['orderStatus' => $status, 'sortBy' => 'OrderDate', 'sortDir' => 'ASC'], 'orders', confirmPages: true));
        }

        return $orders;
    }

    /**
     * @param  array<string, mixed>  $shopifyOrder
     * @return array<string, mixed>
     */
    public function createOrder(array $shopifyOrder): array
    {
        return $this->transport->post('/orders/createorder', $this->payloads->build($shopifyOrder));
    }
}
