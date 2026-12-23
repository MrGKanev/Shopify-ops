<?php

namespace Tests\Unit\Domain\Reports;

use App\Domain\Reports\ShippingMarginAnalyzer;
use PHPUnit\Framework\TestCase;

class ShippingMarginAnalyzerTest extends TestCase
{
    public function test_it_matches_orders_filters_losses_and_builds_carrier_summary(): void
    {
        $analyzer = new ShippingMarginAnalyzer;
        $rows = $analyzer->analyze([
            $this->shipment('6001', 40, 0, 'fedex'),
            $this->shipment('6002', 12, 0, 'ups'),
            $this->shipment('6001', 100, 0, 'fedex', true),
            $this->shipment('9999', 100, 0, 'ups'),
        ], [
            ['id' => 1, 'order_number' => '6001', 'email' => 'a@example.com', 'total_price' => '99.00', 'shipping_lines' => [['price' => '5.00'], ['price' => '5.00']]],
            ['id' => 2, 'order_number' => '6002', 'shipping_lines' => [['price' => '10.00']]],
        ], 15);

        $this->assertCount(1, $rows);
        $this->assertSame(40.0, $rows[0]['ship_cost']);
        $this->assertSame(10.0, $rows[0]['shipping_charged']);
        $this->assertSame(30.0, $rows[0]['loss']);
        $this->assertSame([['carrier' => 'fedex', 'count' => 1, 'total_loss' => 30.0, 'avg_loss' => 30.0]], $analyzer->byCarrier($rows));
    }

    private function shipment(string $number, float $cost, float $insurance, string $carrier, bool $voided = false): array
    {
        return ['orderId' => 1, 'orderNumber' => $number, 'shipDate' => '2026-06-10T00:00:00Z', 'carrierCode' => $carrier, 'serviceCode' => 'ground', 'shipmentCost' => $cost, 'insuranceCost' => $insurance, 'voided' => $voided];
    }

    public function test_imported_cost_thresholds_use_exact_decimals_and_order_prefixes_are_not_stripped(): void
    {
        $analyzer = new ShippingMarginAnalyzer;
        $label = [...$this->shipment('WEB-1001', 1, 0, 'ups'), 'shipmentId' => '1', 'imported_billing_cost' => '100000000001.123456', 'imported_billing_currency' => 'USD'];
        $order = ['order_number' => 'WEB-1001', 'currency' => 'USD', 'shipping_lines' => [['price' => '100000000000.123456']]];

        $rows = $analyzer->analyze([$label], [$order], 0.999999);

        $this->assertSame('1.000000', $rows[0]['imported_loss']);
        $this->assertSame('100000000001.123456', $rows[0]['imported_cost']);
        $this->assertSame([], $analyzer->analyze([$label], [array_replace($order, ['order_number' => '1001'])], 0));
        $this->assertSame([], $analyzer->analyze([$label], [$order], 1.0));
    }

    public function test_imported_cost_in_another_currency_is_not_compared_with_order_shipping(): void
    {
        $analyzer = new ShippingMarginAnalyzer;
        $label = [...$this->shipment('7001', 8, 0, 'ups'), 'shipmentId' => '1', 'currencyCode' => 'USD', 'imported_billing_cost' => '1500.00', 'imported_billing_currency' => 'JPY'];
        $order = ['order_number' => '7001', 'currency' => 'USD', 'shipping_lines' => [['price' => '10.00']]];

        $this->assertSame([], $analyzer->analyze([$label], [$order], 0));

        $rows = $analyzer->analyze([[...$label, 'shipmentCost' => 25]], [$order], 0);

        $this->assertNull($rows[0]['imported_cost']);
        $this->assertSame(25.0, $rows[0]['ship_cost']);
        $this->assertSame(15.0, $rows[0]['loss']);
    }
}
