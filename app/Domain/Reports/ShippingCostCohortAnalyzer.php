<?php

namespace App\Domain\Reports;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Flags shipment costs well above the median of their comparable peers. Each sample is compared with the median of the
 * other samples in its cohort, so a single outlier does not raise its own benchmark.
 */
class ShippingCostCohortAnalyzer
{
    public const int MINIMUM_PEERS = 5;

    public const string OUTLIER_FACTOR = '1.5';

    /** Billable weights are compared in bands of this many grams. */
    public const int WEIGHT_BAND_GRAMS = 500;

    public function weightBand(float $grams): int
    {
        return (int) floor($grams / self::WEIGHT_BAND_GRAMS) * self::WEIGHT_BAND_GRAMS;
    }

    /**
     * Cohorts keep their insertion order; samples inside a cohort are reported from the lowest to the highest cost.
     *
     * @template TSample
     *
     * @param  array<array-key, list<array{cost: BigDecimal, sample: TSample}>>  $cohorts
     * @return list<array{sample: TSample, cost: BigDecimal, peer_median: BigDecimal, peer_count: int}>
     */
    public function outliers(array $cohorts): array
    {
        $outliers = [];
        foreach ($cohorts as $cohort) {
            if (count($cohort) <= self::MINIMUM_PEERS) {
                continue;
            }

            usort($cohort, fn (array $a, array $b): int => $a['cost']->compareTo($b['cost']));
            $costs = array_column($cohort, 'cost');
            foreach ($cohort as $index => $member) {
                $median = $this->peerMedian($costs, $index);
                if ($median->isLessThanOrEqualTo(0) || $member['cost']->isLessThan($median->multipliedBy(self::OUTLIER_FACTOR))) {
                    continue;
                }

                $outliers[] = ['sample' => $member['sample'], 'cost' => $member['cost'], 'peer_median' => $median, 'peer_count' => count($cohort) - 1];
            }
        }

        return $outliers;
    }

    /**
     * Median of every cost except the one at $index. Costs must be sorted ascending and hold at least three values.
     *
     * @param  list<BigDecimal>  $sortedCosts
     */
    public function peerMedian(array $sortedCosts, int $index): BigDecimal
    {
        $count = count($sortedCosts) - 1;
        $middle = intdiv($count, 2);
        $upper = $sortedCosts[$middle + (int) ($index <= $middle)];
        if ($count % 2 === 1) {
            return $upper;
        }

        $lower = $sortedCosts[$middle - 1 + (int) ($index < $middle)];

        return $lower->plus($upper)->dividedBy(2, 6, RoundingMode::HalfUp);
    }
}
