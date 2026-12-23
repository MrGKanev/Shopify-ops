<?php

namespace App\Models\StoreSettings;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A store's shipment movement monitoring settings, read from the stored JSON with each value clamped to its allowed range.
 *
 * @implements Arrayable<string, bool|int|list<string>>
 */
final readonly class MovementPolicy implements Arrayable
{
    /** @var list<string> */
    public const array DEFAULT_CARRIERS = ['ups', 'fedex', 'usps', 'stamps_com'];

    /**
     * @param  list<string>  $carriers
     */
    public function __construct(
        public bool $accessVerified,
        public int $lookbackDays,
        public int $acceptanceHours,
        public int $staleHours,
        public int $maxLabels,
        public int $dailyLimit,
        public array $carriers,
    ) {}

    public static function fromStored(mixed $stored): self
    {
        $policy = is_array($stored) ? $stored : [];
        $accessVerified = $policy['access_verified'] ?? null;

        return new self(
            accessVerified: $accessVerified === true || $accessVerified === '1' || $accessVerified === 1,
            lookbackDays: max(1, min(90, (int) ($policy['lookback_days'] ?? 30))),
            acceptanceHours: max(1, min(720, (int) ($policy['acceptance_hours'] ?? 48))),
            staleHours: max(1, min(2160, (int) ($policy['stale_hours'] ?? 72))),
            maxLabels: max(1, min(10, (int) ($policy['max_labels'] ?? 5))),
            dailyLimit: max(0, min(1000, (int) ($policy['daily_limit'] ?? 100))),
            carriers: array_values($policy['carriers'] ?? self::DEFAULT_CARRIERS),
        );
    }

    /**
     * The same policy with tracking access no longer verified, used when the ShipStation credentials change.
     */
    public function withoutAccessVerification(): self
    {
        return new self(false, $this->lookbackDays, $this->acceptanceHours, $this->staleHours, $this->maxLabels, $this->dailyLimit, $this->carriers);
    }

    /** @return array{access_verified: bool, lookback_days: int, acceptance_hours: int, stale_hours: int, max_labels: int, daily_limit: int, carriers: list<string>} */
    public function toArray(): array
    {
        return [
            'access_verified' => $this->accessVerified,
            'lookback_days' => $this->lookbackDays,
            'acceptance_hours' => $this->acceptanceHours,
            'stale_hours' => $this->staleHours,
            'max_labels' => $this->maxLabels,
            'daily_limit' => $this->dailyLimit,
            'carriers' => $this->carriers,
        ];
    }
}
