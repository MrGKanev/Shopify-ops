<?php

namespace App\Domain\Orders;

use App\Domain\Reports\Concerns\NormalizesText;

class TrackingFeedBuilder
{
    use NormalizesText;

    /**
     * @param list<array<string, mixed>> $orders
     * @param list<array<string, mixed>> $shipments

     * @return array{number: string, found: bool, shipments: list<array<string, string|null>>} */
    public function build(string $number, array $orders, array $shipments): array
    {
        $order = $orders[0] ?? null;
        if ($order === null) {
            return ['number' => $number, 'found' => false, 'shipments' => []];
        }

        $orderId = $this->text($order['orderId'] ?? '');
        $status = $this->text($order['orderStatus'] ?? '');
        $rows = $shipments === [] ? [[]] : $shipments;

        return [
            'number' => $number,
            'found' => true,
            'shipments' => array_map(fn (array $shipment): array => $this->shipment(
                $shipment,
                $orderId,
                $status,
            ), $rows),
        ];
    }

    /**
     * @param array<string, mixed> $shipment
     * @return array<string, string|null> */
    private function shipment(array $shipment, string $fallbackOrderId, string $fallbackStatus): array
    {
        $carrier = $this->text($shipment['carrierCode'] ?? '');
        $tracking = $this->text($shipment['trackingNumber'] ?? '');
        $orderId = $this->text($shipment['orderId'] ?? $fallbackOrderId);
        $baseUrl = [
            'usps' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=',
            'stamps_com' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=',
            'fedex' => 'https://www.fedex.com/fedextrack/?tracknumbers=',
            'ups' => 'https://www.ups.com/track?tracknum=',
            'dhl' => 'https://www.dhl.com/en/express/tracking.html?AWB=',
            'ontrac' => 'https://www.ontrac.com/tracking/?number=',
            'lasership' => 'https://www.lasership.com/track/',
        ][strtolower($carrier)] ?? null;

        return [
            'orderId' => $orderId,
            'orderStatus' => $this->text($shipment['orderStatus'] ?? $fallbackStatus),
            'carrierCode' => $carrier,
            'serviceCode' => $this->text($shipment['serviceCode'] ?? ''),
            'trackingNumber' => $tracking,
            'shipDate' => $this->text($shipment['shipDate'] ?? ''),
            'trackingUrl' => $baseUrl !== null && $tracking !== '' ? $baseUrl.urlencode($tracking) : null,
            'ssUrl' => ctype_digit($orderId) ? 'https://app.shipstation.com/#!/orders/order-details/'.$orderId : null,
        ];
    }
}
