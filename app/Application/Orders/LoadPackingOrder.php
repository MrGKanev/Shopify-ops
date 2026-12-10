<?php

namespace App\Application\Orders;

use App\Integrations\Shopify\Contracts\ShopifyTransport;
use App\Integrations\Shopify\ShopifyQueries;
use App\Models\Store;
use Illuminate\Validation\ValidationException;

class LoadPackingOrder
{
    public function __construct(private readonly ShopifyTransport $shopify) {}

    /** @return array{order_gid: string, order_number: string, fingerprint: string, lines: list<array{key: string, name: string, sku: string, barcode: string, quantity: int, scanned: int}>} */
    public function handle(Store $store, string $number): array
    {
        $number = ltrim(trim($number), '#');
        if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $number) !== 1) {
            $this->fail('The Shopify order number is invalid.');
        }
        $result = $this->shopify->graphql($store, ShopifyQueries::get('PackingOrder'), ['query' => 'name:'.$number]);
        $connection = $result['data']['orders'] ?? null;
        if (! is_array($connection) || ! is_array($connection['nodes'] ?? null) || ($connection['pageInfo']['hasNextPage'] ?? null) !== false) {
            $this->fail('The complete order could not be verified.');
        }
        $matches = array_values(array_filter($connection['nodes'], fn (mixed $order): bool => is_array($order) && ltrim((string) ($order['name'] ?? ''), '#') === $number));
        if (count($matches) !== 1) {
            $this->fail('Exactly one matching Shopify order is required.');
        }
        $order = $matches[0];
        // shortcut: orders above 250 lines are refused; add cursor pagination when warehouse demand requires it.
        if (! is_string($order['id'] ?? null) || ! is_string($order['updatedAt'] ?? null) || ! array_key_exists('cancelledAt', $order) || $order['cancelledAt'] !== null || ($order['test'] ?? null) !== false
            || ! is_array($order['lineItems']['nodes'] ?? null) || ($order['lineItems']['pageInfo']['hasNextPage'] ?? null) !== false) {
            $this->fail('Packing requires a complete, non-cancelled, non-test order with at most 250 lines.');
        }
        $lines = [];
        foreach ($order['lineItems']['nodes'] as $line) {
            if (! is_array($line) || ! is_bool($line['requiresShipping'] ?? null) || ! is_int($line['unfulfilledQuantity'] ?? null) || $line['unfulfilledQuantity'] < 0) {
                $this->fail('The complete order could not be verified.');
            }
            if (! $line['requiresShipping'] || $line['unfulfilledQuantity'] === 0) {
                continue;
            }
            $sku = is_string($line['sku'] ?? null) ? trim($line['sku']) : '';
            $barcode = is_string($line['variant']['barcode'] ?? null) ? trim($line['variant']['barcode']) : '';
            $key = $line['variant']['id'] ?? $line['id'] ?? null;
            if (! is_string($key) || ! is_string($line['name'] ?? null) || ($sku === '' && $barcode === '')) {
                $this->fail('Every physical item needs an identifiable SKU or barcode.');
            }
            if (isset($lines[$key]) && ($lines[$key]['sku'] !== $sku || $lines[$key]['barcode'] !== $barcode)) {
                $this->fail('Item codes are ambiguous. Correct the catalog before packing.');
            }
            $lines[$key] ??= ['key' => $key, 'name' => $line['name'], 'sku' => $sku, 'barcode' => $barcode, 'quantity' => 0, 'scanned' => 0];
            $lines[$key]['quantity'] += $line['unfulfilledQuantity'];
        }
        $codes = [];
        foreach ($lines as $key => $line) {
            foreach (array_unique(array_filter([$line['sku'], $line['barcode']], fn (string $code): bool => $code !== '')) as $code) {
                if (isset($codes[$code]) && $codes[$code] !== $key) {
                    $this->fail('Item codes are ambiguous. Correct the catalog before packing.');
                }
                $codes[$code] = $key;
            }
        }
        if ($lines === [] || array_sum(array_column($lines, 'quantity')) > 10000) {
            $this->fail('Packing requires between 1 and 10000 unfulfilled physical units.');
        }
        ksort($lines);
        $fingerprint = hash('sha256', json_encode([$order['id'], $order['updatedAt'], $lines], JSON_THROW_ON_ERROR));

        return ['order_gid' => $order['id'], 'order_number' => $order['name'], 'fingerprint' => $fingerprint, 'lines' => array_values($lines)];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['packing' => __($message)]);
    }
}
