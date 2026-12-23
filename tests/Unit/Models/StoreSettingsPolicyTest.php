<?php

namespace Tests\Unit\Models;

use App\Models\StoreSettings\MovementPolicy;
use App\Models\StoreSettings\OperationalDigestPolicy;
use App\Models\StoreSettings\ReturnExceptionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StoreSettingsPolicyTest extends TestCase
{
    public function test_movement_policy_uses_defaults_when_nothing_is_stored(): void
    {
        $this->assertSame([
            'access_verified' => false,
            'lookback_days' => 30,
            'acceptance_hours' => 48,
            'stale_hours' => 72,
            'max_labels' => 5,
            'daily_limit' => 100,
            'carriers' => ['ups', 'fedex', 'usps', 'stamps_com'],
        ], MovementPolicy::fromStored(null)->toArray());
    }

    public function test_movement_policy_clamps_each_value_to_its_range(): void
    {
        $policy = MovementPolicy::fromStored([
            'lookback_days' => 500,
            'acceptance_hours' => 0,
            'stale_hours' => 9999,
            'max_labels' => -3,
            'daily_limit' => -1,
            'carriers' => ['b' => 'ups'],
        ])->toArray();

        $this->assertSame(90, $policy['lookback_days']);
        $this->assertSame(1, $policy['acceptance_hours']);
        $this->assertSame(2160, $policy['stale_hours']);
        $this->assertSame(1, $policy['max_labels']);
        $this->assertSame(0, $policy['daily_limit']);
        $this->assertSame(['ups'], $policy['carriers']);
    }

    /** @return array<string, array{mixed, bool}> */
    public static function accessVerifiedValues(): array
    {
        return [
            'boolean true' => [true, true],
            'form string one' => ['1', true],
            'integer one' => [1, true],
            'string true' => ['true', false],
            'boolean false' => [false, false],
        ];
    }

    #[DataProvider('accessVerifiedValues')]
    public function test_movement_policy_accepts_only_explicit_access_verification(mixed $stored, bool $expected): void
    {
        $this->assertSame($expected, MovementPolicy::fromStored(['access_verified' => $stored])->accessVerified);
    }

    public function test_revoking_access_verification_keeps_the_other_settings(): void
    {
        $policy = MovementPolicy::fromStored(['access_verified' => true, 'daily_limit' => 7, 'carriers' => ['ups']])->withoutAccessVerification()->toArray();

        $this->assertFalse($policy['access_verified']);
        $this->assertSame(7, $policy['daily_limit']);
        $this->assertSame(['ups'], $policy['carriers']);
    }

    public function test_return_exception_policy_falls_back_per_field_for_invalid_values(): void
    {
        $this->assertSame(
            ['approval_days' => 4, 'processing_days' => 3, 'exchange_days' => 5],
            ReturnExceptionPolicy::fromStored(['approval_days' => '4', 'processing_days' => 91, 'exchange_days' => 'soon'])->toArray(),
        );
    }

    public function test_operational_digest_policy_falls_back_per_field_for_invalid_values(): void
    {
        $this->assertSame(['sla_days' => 3, 'lookback_days' => 30], OperationalDigestPolicy::fromStored('not-json')->toArray());
        $this->assertSame(
            ['sla_days' => 365, 'lookback_days' => 30],
            OperationalDigestPolicy::fromStored(['sla_days' => '365', 'lookback_days' => 0])->toArray(),
        );
    }
}
