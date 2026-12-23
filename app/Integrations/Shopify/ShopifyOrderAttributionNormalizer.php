<?php

namespace App\Integrations\Shopify;

/**
 * Maps the marketing side of an order: discount code applications and the customer journey.
 */
class ShopifyOrderAttributionNormalizer
{
    /**
     * @param  array<mixed>  $discountApplications
     * @return list<array<string, mixed>>
     */
    public function discountCodes(array $discountApplications): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $discount): ?array => is_array($discount) ? $this->discountCode($discount) : null,
            $discountApplications,
        )));
    }

    /**
     * @param  array<string, mixed>  $journey
     * @return array{days_to_conversion: mixed, first_visit: array<string, mixed>|null, last_visit: array<string, mixed>|null}
     */
    public function customerJourney(array $journey): array
    {
        return [
            'days_to_conversion' => $journey['daysToConversion'] ?? null,
            'first_visit' => $this->visit($journey['firstVisit'] ?? null),
            'last_visit' => $this->visit($journey['lastVisit'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $discount
     * @return array<string, mixed>|null
     */
    private function discountCode(array $discount): ?array
    {
        if (($discount['__typename'] ?? '') !== 'DiscountCodeApplication') {
            return null;
        }

        $code = trim((string) ($discount['code'] ?? ''));

        if ($code === '') {
            return null;
        }

        $value = is_array($discount['value'] ?? null) ? $discount['value'] : [];
        $valueTypename = (string) ($value['__typename'] ?? '');
        $type = match ($valueTypename) {
            'MoneyV2' => 'fixed_amount',
            'PricingPercentageValue' => 'percentage',
            default => mb_strtolower($valueTypename),
        };

        return [
            'code' => $code,
            'amount' => $value['amount'] ?? (isset($value['percentage']) ? (string) $value['percentage'] : ''),
            'type' => $type,
            'allocation_method' => mb_strtolower((string) ($discount['allocationMethod'] ?? '')),
            'target_selection' => mb_strtolower((string) ($discount['targetSelection'] ?? '')),
            'target_type' => mb_strtolower((string) ($discount['targetType'] ?? '')),
        ];
    }

    /** @return array<string, mixed>|null */
    private function visit(mixed $visit): ?array
    {
        if (! is_array($visit)) {
            return null;
        }

        $utm = is_array($visit['utmParameters'] ?? null) ? $visit['utmParameters'] : [];

        return [
            'landing_page' => (string) ($visit['landingPage'] ?? ''),
            'referrer_url' => (string) ($visit['referrerUrl'] ?? ''),
            'source' => (string) ($visit['source'] ?? ''),
            'utm' => [
                'source' => (string) ($utm['source'] ?? ''),
                'medium' => (string) ($utm['medium'] ?? ''),
                'campaign' => (string) ($utm['campaign'] ?? ''),
            ],
        ];
    }
}
