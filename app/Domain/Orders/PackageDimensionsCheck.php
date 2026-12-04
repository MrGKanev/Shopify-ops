<?php

namespace App\Domain\Orders;

class PackageDimensionsCheck
{
    private const FIELDS = ['length', 'width', 'height'];

    /**
     * ShipStation documents length, width and height as numbers but not how an unset value is returned,
     * so an absent object, an absent or null field and zero are all treated as not entered.
     * Anything that is not a positive finite number is reported, never accepted.
     *
     * @return array<string, 'missing'|'zero'|'invalid'> the problem per dimension; empty when all three are usable
     */
    public function problems(mixed $dimensions): array
    {
        $problems = [];
        foreach (self::FIELDS as $field) {
            $value = is_array($dimensions) ? ($dimensions[$field] ?? null) : $dimensions;
            if ($value === null || $value === '') {
                $problems[$field] = 'missing';
            } elseif (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
                $problems[$field] = 'invalid';
            } elseif ((float) $value === 0.0) {
                $problems[$field] = 'zero';
            }
        }

        return $problems;
    }
}
