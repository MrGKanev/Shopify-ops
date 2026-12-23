<?php

namespace Tests\Unit\Application\Notifications;

use App\Application\Notifications\RowRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RowRuleTest extends TestCase
{
    /** @return array<string, array{0: RowRule, 1: int, 2: bool}> */
    public static function cases(): array
    {
        return [
            'disabled rule never matches' => [new RowRule(false, 0), 10, false],
            'rows below the minimum' => [new RowRule(true, 5), 4, false],
            'rows exactly at the minimum' => [new RowRule(true, 5), 5, true],
            'rows above the minimum' => [new RowRule(true, 5), 6, true],
            'zero rows reported when zero is included' => [new RowRule(true, 0, true), 0, true],
            'zero rows suppressed when zero is excluded' => [new RowRule(true, 0, false), 0, false],
            'one row still reported when zero is excluded' => [new RowRule(true, 0, false), 1, true],
            'minimum still applies when zero is included' => [new RowRule(true, 1, true), 0, false],
        ];
    }

    #[DataProvider('cases')]
    public function test_matches_only_enabled_rules_at_or_above_the_minimum(RowRule $rule, int $rows, bool $expected): void
    {
        $this->assertSame($expected, $rule->matches($rows));
    }
}
