<?php

namespace Tests\Unit\Domain\Reports;

use App\Domain\Reports\WeightUnitConverter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class WeightUnitConverterTest extends TestCase
{
    #[TestWith(['250', 'grams', 250.0])]
    #[TestWith([1.5, 'kilograms', 1500.0])]
    #[TestWith([2, ' Pounds ', 907.18474])]
    #[TestWith(['16', 'OUNCES', 453.59237])]
    #[TestWith([250, 'g', 250.0])]
    #[TestWith([2, 'KG', 2000.0])]
    #[TestWith([16, 'oz', 453.59237])]
    #[TestWith([1, 'lb', 453.59237])]
    #[TestWith([2, 'lbs', 907.18474])]
    #[TestWith([1, 'pound', 453.59237])]
    public function test_converts_supported_units_to_grams(mixed $value, string $unit, float $grams): void
    {
        $this->assertEqualsWithDelta($grams, (new WeightUnitConverter)->grams($value, $unit), 0.000001);
    }

    #[TestWith([0, 'grams'])]
    #[TestWith([-1, 'grams'])]
    #[TestWith(['heavy', 'grams'])]
    #[TestWith([null, 'grams'])]
    #[TestWith([10, 'stone'])]
    #[TestWith([10, null])]
    #[TestWith(['1e308', 'kilograms'])]
    public function test_rejects_non_positive_non_numeric_unknown_unit_and_overflowing_weights(mixed $value, mixed $unit): void
    {
        $this->assertNull((new WeightUnitConverter)->grams($value, $unit));
    }
}
