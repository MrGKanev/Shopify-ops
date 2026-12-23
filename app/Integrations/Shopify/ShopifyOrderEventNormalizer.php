<?php

namespace App\Integrations\Shopify;

use App\Domain\Orders\OrderEventClassifier;

class ShopifyOrderEventNormalizer
{
    public function __construct(private readonly OrderEventClassifier $classifier = new OrderEventClassifier) {}

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function normalize(array $event, string $fallbackOrderGid): array
    {
        $subjectGid = (string) ($event['subjectId'] ?? '');

        if ($subjectGid === '') {
            $subjectGid = $fallbackOrderGid;
        }

        $action = mb_strtolower((string) ($event['action'] ?? ''));

        return [
            'id' => $this->legacyId($event['id'] ?? null),
            'admin_graphql_api_id' => $event['id'] ?? '',
            'verb' => $action,
            'action' => $action,
            'created_at' => $event['createdAt'] ?? '',
            'message' => (string) ($event['message'] ?? ''),
            'subject_id' => $this->legacyId($subjectGid),
            'subject_type' => mb_strtolower((string) ($event['subjectType'] ?? 'Order')),
            'subject_graphql_api_id' => $subjectGid,
            'app_title' => $event['appTitle'] ?? '',
        ];
    }

    /** @param array<string, mixed> $event */
    public function isAddressChangeEvent(array $event): bool
    {
        return $this->classifier->isAddressChangeEvent($event);
    }

    /** @param array<string, mixed> $event */
    public function isOrderEditEvent(array $event): bool
    {
        return $this->classifier->isOrderEditEvent($event);
    }

    private function legacyId(mixed $graphqlId): int|string
    {
        $id = '';

        if (is_string($graphqlId) && preg_match('~/([0-9]+)(?:\?.*)?$~', $graphqlId, $matches) === 1) {
            $id = $matches[1];
        }

        return ctype_digit($id) ? (int) $id : $id;
    }
}
