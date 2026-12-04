<?php

namespace Tests\Unit;

use App\Domain\Orders\PackageDimensionsCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PackageDimensionsCheckTest extends TestCase
{
    /** @param array<string, string> $expected */
    #[DataProvider('dimensions')]
    public function test_names_each_unusable_dimension(mixed $dimensions, array $expected): void
    {
        $this->assertSame($expected, (new PackageDimensionsCheck)->problems($dimensions));
    }

    /** @return array<string, array{mixed, array<string, string>}> */
    public static function dimensions(): array
    {
        $all = fn (string $problem): array => ['length' => $problem, 'width' => $problem, 'height' => $problem];

        return [
            'complete' => [['units' => 'inches', 'length' => 7, 'width' => 5.5, 'height' => '6'], []],
            'no object' => [null, $all('missing')],
            'empty object' => [[], $all('missing')],
            'all zero' => [['length' => 0, 'width' => '0', 'height' => 0.0], $all('zero')],
            'one of each' => [['length' => null, 'width' => 0, 'height' => 3], ['length' => 'missing', 'width' => 'zero']],
            'negative and text' => [['length' => -1, 'width' => 'big', 'height' => 3], ['length' => 'invalid', 'width' => 'invalid']],
            'not an object' => ['10x10x10', $all('invalid')],
        ];
    }
}
