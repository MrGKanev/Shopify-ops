<?php

namespace App\Integrations\ShipStation;

use App\Domain\Orders\PhoneNumberValidator;
use SensitiveParameter;

/**
 * One store's ShipStation V1 connection: delegates each capability to its client over a shared transport.
 */
class ShipStationClient implements ShipStationClientContract
{
    private readonly ShipStationOrderPayload $orderPayloads;

    private readonly ShipStationOrdersClient $orders;

    private readonly ShipStationShipmentsClient $shipments;

    private readonly ShipStationAccountClient $account;

    private readonly ShipStationWebhooksClient $webhooks;

    public function __construct(
        #[SensitiveParameter] string $apiKey,
        #[SensitiveParameter] string $apiSecret,
        PhoneNumberValidator $phones = new PhoneNumberValidator,
        string $shopTimezone = 'UTC',
        ?int $storeId = null,
    ) {
        $transport = new ShipStationTransport($apiKey, $apiSecret, $shopTimezone, $storeId);
        $this->orderPayloads = new ShipStationOrderPayload($phones);
        $this->orders = new ShipStationOrdersClient($transport, $this->orderPayloads);
        $this->shipments = new ShipStationShipmentsClient($transport);
        $this->account = new ShipStationAccountClient($transport);
        $this->webhooks = new ShipStationWebhooksClient($transport);
    }

    public function webhookSubscriptions(): array
    {
        return $this->webhooks->webhookSubscriptions();
    }

    public function subscribeWebhook(string $url, string $topic, int $storeId): int
    {
        return $this->webhooks->subscribeWebhook($url, $topic, $storeId);
    }

    public function unsubscribeWebhook(int $id): void
    {
        $this->webhooks->unsubscribeWebhook($id);
    }

    public function webhookResource(string $url, string $topic, int $storeId): array
    {
        return $this->webhooks->webhookResource($url, $topic, $storeId);
    }

    public function recentMonitoringShipments(int $storeId, string $since): array
    {
        return $this->webhooks->recentMonitoringShipments($storeId, $since);
    }

    public function customsProducts(): array
    {
        return $this->account->customsProducts();
    }

    public function refreshStore(int $storeId): void
    {
        $this->account->refreshStore($storeId);
    }

    public function refreshStatus(int $storeId): array
    {
        return $this->account->refreshStatus($storeId);
    }

    public function getWarehouse(int $warehouseId): array
    {
        return $this->account->getWarehouse($warehouseId);
    }

    public function healthCheck(): void
    {
        $this->orders->healthCheck();
    }

    public function getOrder(int $orderId): array
    {
        return $this->orders->getOrder($orderId);
    }

    public function updateOrder(array $payload): array
    {
        return $this->orders->updateOrder($payload);
    }

    public function holdOrder(int $orderId, string $holdUntil): void
    {
        $this->orders->holdOrder($orderId, $holdUntil);
    }

    public function restoreOrder(int $orderId): void
    {
        $this->orders->restoreOrder($orderId);
    }

    public function addOrderTag(int $orderId, int $tagId): void
    {
        $this->orders->addOrderTag($orderId, $tagId);
    }

    public function findByOrderNumber(string $orderNumber, ?int $shipStationStoreId = null): array
    {
        return $this->orders->findByOrderNumber($orderNumber, $shipStationStoreId);
    }

    public function fetchAllOrders(string $startDate, string $endDate): array
    {
        return $this->orders->fetchAllOrders($startDate, $endDate);
    }

    public function fetchAwaitingOrders(): array
    {
        return $this->orders->fetchAwaitingOrders();
    }

    public function fetchBacklogOrders(int $storeId): array
    {
        return $this->orders->fetchBacklogOrders($storeId);
    }

    public function fetchActiveOrders(): array
    {
        return $this->orders->fetchActiveOrders();
    }

    public function createOrder(array $shopifyOrder): array
    {
        return $this->orders->createOrder($shopifyOrder);
    }

    public function buildOrderPayload(array $shopifyOrder): array
    {
        return $this->orderPayloads->build($shopifyOrder);
    }

    public function getRates(array $request): array
    {
        return $this->shipments->getRates($request);
    }

    public function getOrderShipments(string $orderNumber, bool $includeItems = false): array
    {
        return $this->shipments->getOrderShipments($orderNumber, $includeItems);
    }

    public function getOrderCostShipments(int $orderId, int $storeId, string $startDate, string $endDate): array
    {
        return $this->shipments->getOrderCostShipments($orderId, $storeId, $startDate, $endDate);
    }

    public function fetchShipmentsByDate(string $startDate, string $endDate, ?int $storeId = null): array
    {
        return $this->shipments->fetchShipmentsByDate($startDate, $endDate, $storeId);
    }

    public function fetchVoidedShipments(string $startDate, string $endDate, ?int $storeId = null): array
    {
        return $this->shipments->fetchVoidedShipments($startDate, $endDate, $storeId);
    }
}
