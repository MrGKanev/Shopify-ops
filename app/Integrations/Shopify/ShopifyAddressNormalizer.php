<?php

namespace App\Integrations\Shopify;

/**
 * Maps a GraphQL MailingAddress to the legacy REST address shape.
 */
class ShopifyAddressNormalizer
{
    /**
     * @param  array<string, mixed>|null  $address
     * @return array<string, mixed>|null
     */
    public function normalize(?array $address): ?array
    {
        if ($address === null) {
            return null;
        }

        return [
            'first_name' => $address['firstName'] ?? '',
            'last_name' => $address['lastName'] ?? '',
            'name' => $address['name'] ?? '',
            'company' => $address['company'] ?? null,
            'address1' => $address['address1'] ?? '',
            'address2' => $address['address2'] ?? '',
            'city' => $address['city'] ?? '',
            'province' => $address['province'] ?? '',
            'province_code' => $address['provinceCode'] ?? '',
            'country' => $address['country'] ?? '',
            'country_code' => $address['countryCodeV2'] ?? '',
            'zip' => $address['zip'] ?? '',
            'phone' => $address['phone'] ?? '',
        ];
    }
}
