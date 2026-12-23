<?php

namespace App\Integrations\ShipStation;

use App\Integrations\Exceptions\UnexpectedResponse;

/**
 * ShipStation webhook subscriptions and the monitoring reads that follow a webhook's resource URL.
 */
class ShipStationWebhooksClient
{
    public function __construct(private readonly ShipStationTransport $transport) {}

    /** @return list<array<string, mixed>> */
    public function webhookSubscriptions(): array
    {
        return $this->transport->items($this->transport->get('/webhooks', []), 'webhooks');
    }

    public function subscribeWebhook(string $url, string $topic, int $storeId): int
    {
        $payload = $this->transport->post('/webhooks/subscribe', ['target_url' => $url, 'event' => $topic, 'store_id' => $storeId, 'friendly_name' => 'Shopify Ops '.$topic]);
        $id = filter_var($payload['WebHookID'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new UnexpectedResponse('ShipStation did not confirm the webhook subscription.');
        }

        return $id;
    }

    public function unsubscribeWebhook(int $id): void
    {
        $response = $this->transport->request()->delete('/webhooks/'.$id);
        if ($response->status() === 404) {
            return;
        }
        $this->transport->checked($response);
        if ($response->json('success') !== true) {
            throw new UnexpectedResponse('ShipStation did not confirm webhook removal.');
        }
    }

    /** @return list<array<string, mixed>> */
    public function webhookResource(string $url, string $topic, int $storeId): array
    {
        $resource = (new WebhookResourceUrl)->parse($url, $topic, $storeId);

        return $this->transport->paginate($resource['path'], $resource['query'], $topic === 'SHIP_NOTIFY' ? 'shipments' : 'orders', confirmPages: true, maximumPages: 20);
    }

    /** @return list<array<string, mixed>> */
    public function recentMonitoringShipments(int $storeId, string $since): array
    {
        return $this->transport->paginate('/shipments', ['storeId' => $storeId, 'createDateStart' => $since, 'includeShipmentItems' => 'true'], 'shipments', confirmPages: true, maximumPages: 20);
    }
}
