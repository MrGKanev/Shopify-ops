<?php

namespace Tests\Unit\Integrations;

use App\Integrations\ShipStation\ShipStationClient;
use Tests\TestCase;

class ShipStationOrderPayloadTest extends TestCase
{
    public function test_every_distinct_shipping_method_is_requested(): void
    {
        $client = new ShipStationClient('key', 'secret');

        $payload = $client->buildOrderPayload(['shipping_lines' => [['title' => 'Express', 'price' => '5'], ['title' => 'Freight', 'price' => '7'], ['title' => 'Express', 'price' => '0']]]);

        $this->assertSame('Express, Freight', $payload['requestedShippingService']);
        $this->assertSame(12.0, $payload['shippingAmount']);
        $this->assertSame('', $client->buildOrderPayload([])['requestedShippingService']);
    }
}
