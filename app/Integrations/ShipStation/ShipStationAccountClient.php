<?php

namespace App\Integrations\ShipStation;

use App\Integrations\Exceptions\UnexpectedResponse;

/**
 * Account-level ShipStation resources: store refreshes, warehouses and the customs product catalog.
 */
class ShipStationAccountClient
{
    public function __construct(private readonly ShipStationTransport $transport) {}

    public function refreshStore(int $storeId): void
    {
        $response = $this->transport->request()->post('/stores/refreshstore?storeId='.$storeId);
        $this->transport->checked($response);
        $this->transport->pauseWhenRateLimitIsExhausted($response);
    }

    /** @return array{status: string|null, refresh_date: string|null} */
    public function refreshStatus(int $storeId): array
    {
        $payload = $this->transport->get('/stores/getrefreshstatus', ['storeId' => $storeId]);
        $reportedStore = $payload['storeId'] ?? null;
        if ($reportedStore !== null && (string) $reportedStore !== (string) $storeId) {
            throw new UnexpectedResponse('ShipStation returned the refresh status of a different store.');
        }
        $status = $payload['status'] ?? null;
        $date = $payload['refreshDate'] ?? null;

        return ['status' => is_scalar($status) && trim((string) $status) !== '' ? trim((string) $status) : null, 'refresh_date' => is_string($date) && trim($date) !== '' ? trim($date) : null];
    }

    /** @return array<string, mixed> */
    public function getWarehouse(int $warehouseId): array
    {
        return $this->transport->get('/warehouses/'.$warehouseId, []);
    }

    /** @return array{products: list<array<string, mixed>>, pages: int, truncated: bool} */
    public function customsProducts(): array
    {
        $products = [];
        $seen = [];
        $page = 1;
        do {
            $payload = $this->transport->get('/products', ['showInactive' => 'false', 'pageSize' => 500, 'page' => $page]);
            if (! is_int($payload['pages'] ?? null) || $payload['pages'] < 0 || ! is_array($payload['products'] ?? null)) {
                throw new UnexpectedResponse('ShipStation could not confirm customs product coverage.');
            }
            foreach ($this->transport->items($payload, 'products') as $product) {
                $id = $product['productId'] ?? null;
                if (! is_scalar($id) || ! ctype_digit((string) $id) || (int) $id < 1) {
                    throw new UnexpectedResponse('ShipStation returned an invalid customs product identity.');
                }
                if (isset($seen[(string) $id])) {
                    if ($seen[(string) $id] !== $product) {
                        throw new UnexpectedResponse('ShipStation customs product changed during pagination.');
                    }

                    continue;
                }
                $seen[(string) $id] = $product;
                $products[] = $product;
            }
            $pages = max(1, $payload['pages']);
            $page++;
        } while ($page <= $pages && $page <= 20);

        return ['products' => $products, 'pages' => $page - 1, 'truncated' => $page <= $pages];
    }
}
