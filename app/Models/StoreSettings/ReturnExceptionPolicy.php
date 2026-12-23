<?php

namespace App\Models\StoreSettings;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Days a return may wait at each stage before it is reported as an exception; invalid stored values fall back to the default.
 *
 * @implements Arrayable<string, int>
 */
final readonly class ReturnExceptionPolicy implements Arrayable
{
    public function __construct(
        public int $approvalDays = 2,
        public int $processingDays = 3,
        public int $exchangeDays = 5,
    ) {}

    public static function fromStored(mixed $stored): self
    {
        $policy = is_array($stored) ? $stored : [];
        $defaults = new self;

        return new self(
            self::days($policy['approval_days'] ?? null, $defaults->approvalDays),
            self::days($policy['processing_days'] ?? null, $defaults->processingDays),
            self::days($policy['exchange_days'] ?? null, $defaults->exchangeDays),
        );
    }

    /** @return array{approval_days: int, processing_days: int, exchange_days: int} */
    public function toArray(): array
    {
        return ['approval_days' => $this->approvalDays, 'processing_days' => $this->processingDays, 'exchange_days' => $this->exchangeDays];
    }

    private static function days(mixed $value, int $default): int
    {
        $validated = filter_var($value ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);

        return $validated === false ? $default : $validated;
    }
}
