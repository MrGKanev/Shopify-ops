<?php

namespace App\Integrations\Concerns;

use UnexpectedValueException;

/**
 * Scalar readers shared by the Shopify order normalizers.
 */
trait NormalizesShopifyValues
{
    /**
     * The numeric REST id: legacyResourceId when present, otherwise the trailing number of the GraphQL id.
     */
    private function legacyId(mixed $legacyResourceId, mixed $graphqlId): int|string
    {
        $id = (string) ($legacyResourceId ?? '');

        if ($id === '' && is_string($graphqlId) && preg_match('~/([0-9]+)(?:\?.*)?$~', $graphqlId, $matches) === 1) {
            $id = $matches[1];
        }

        return ctype_digit($id) ? (int) $id : $id;
    }

    private function nullableString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new UnexpectedValueException("Shopify returned an invalid {$field} value.");
        }

        return $value;
    }
}
