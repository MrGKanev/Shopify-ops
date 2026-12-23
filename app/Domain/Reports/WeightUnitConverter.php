<?php

namespace App\Domain\Reports;

use App\Domain\Reports\Concerns\NormalizesText;

/**
 * Converts untrusted weight values in Shopify, ShipStation and carrier units to grams.
 */
class WeightUnitConverter
{
    use NormalizesText;

    private const array GRAMS_PER_UNIT = [
        'grams' => 1, 'gram' => 1, 'g' => 1,
        'kilograms' => 1000, 'kilogram' => 1000, 'kg' => 1000,
        'ounces' => 28.349523125, 'ounce' => 28.349523125, 'oz' => 28.349523125,
        'pounds' => 453.59237, 'pound' => 453.59237, 'lb' => 453.59237, 'lbs' => 453.59237,
    ];

    /** Returns the positive, finite weight in grams, or null when the value or unit is not usable. */
    public function grams(mixed $value, mixed $unit): ?float
    {
        $number = is_numeric($value) && is_finite((float) $value) && (float) $value > 0 ? (float) $value : null;
        $factor = self::GRAMS_PER_UNIT[strtolower($this->text($unit))] ?? null;
        $grams = $number !== null && $factor !== null ? $number * $factor : null;

        return $grams !== null && is_finite($grams) ? $grams : null;
    }
}
