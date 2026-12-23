<?php

namespace Tests\Unit\Application\Orders;

use App\Application\Orders\ShipStationIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShipStationIdentifierTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function values(): array
    {
        return [
            'positive integer' => [42, 42],
            'digit string' => ['42', 42],
            'leading zeros' => ['007', 7],
            'eighteen digits' => ['999999999999999999', 999999999999999999],
            'zero integer' => [0, null],
            'zero string' => ['000', null],
            'negative integer' => [-5, null],
            'signed string' => ['+5', null],
            'negative string' => ['-5', null],
            'nineteen digits' => ['1000000000000000000', null],
            'surrounding whitespace' => [' 42', null],
            'trailing newline' => ["42\n", null],
            'decimal string' => ['4.2', null],
            'float' => [42.0, null],
            'boolean' => [true, null],
            'empty string' => ['', null],
            'null' => [null, null],
            'array' => [[42], null],
        ];
    }

    #[DataProvider('values')]
    public function test_accepts_only_positive_integers_and_plain_digit_strings(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, ShipStationIdentifier::positiveInt($value));
    }
}
