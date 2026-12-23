<?php

namespace App\Models\StoreSettings;

use Illuminate\Contracts\Support\Arrayable;

/**
 * The operational digest's fulfillment SLA and lookback window; invalid stored values fall back to the default.
 *
 * @implements Arrayable<string, int>
 */
final readonly class OperationalDigestPolicy implements Arrayable
{
    public function __construct(
        public int $slaDays = 3,
        public int $lookbackDays = 30,
    ) {}

    public static function fromStored(mixed $stored): self
    {
        $policy = is_array($stored) ? $stored : [];
        $defaults = new self;

        return new self(
            self::days($policy['sla_days'] ?? null, $defaults->slaDays),
            self::days($policy['lookback_days'] ?? null, $defaults->lookbackDays),
        );
    }

    /** @return array{sla_days: int, lookback_days: int} */
    public function toArray(): array
    {
        return ['sla_days' => $this->slaDays, 'lookback_days' => $this->lookbackDays];
    }

    private static function days(mixed $value, int $default): int
    {
        $validated = filter_var($value ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);

        return $validated === false ? $default : $validated;
    }
}
