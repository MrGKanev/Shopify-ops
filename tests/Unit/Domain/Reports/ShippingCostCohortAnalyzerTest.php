<?php

namespace Tests\Unit\Domain\Reports;

use App\Domain\Reports\ShippingCostCohortAnalyzer;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ShippingCostCohortAnalyzerTest extends TestCase
{
    public function test_a_cohort_needs_five_peers_besides_the_flagged_sample(): void
    {
        $analyzer = new ShippingCostCohortAnalyzer;

        $tooSmall = $analyzer->outliers(['a' => $this->cohort(['10', '10', '10', '10', '30'])]);
        $smallest = $analyzer->outliers(['a' => $this->cohort(['10', '10', '10', '10', '10', '30'])]);

        $this->assertSame([], $tooSmall);
        $this->assertSame([['sample' => 5, 'cost' => '30', 'peer_median' => '10', 'peer_count' => 5]], $this->plain($smallest));
    }

    public function test_each_sample_is_compared_with_the_median_of_the_other_samples(): void
    {
        $outliers = (new ShippingCostCohortAnalyzer)->outliers(['a' => $this->cohort(['10', '10', '10', '16', '16', '16'])]);

        $this->assertSame([3, 4, 5], array_column($outliers, 'sample'), 'Including the sample itself would raise the median to 13 and hide all three.');
        $this->assertSame(['10', '10', '10'], array_map(strval(...), array_column($outliers, 'peer_median')));
    }

    public function test_an_even_number_of_peers_averages_the_two_middle_costs(): void
    {
        $outliers = (new ShippingCostCohortAnalyzer)->outliers(['a' => $this->cohort(['10', '10', '12', '12', '14', '14', '40'])]);

        $this->assertSame([['sample' => 6, 'cost' => '40', 'peer_median' => '12.000000', 'peer_count' => 6]], $this->plain($outliers));
    }

    public function test_a_cost_of_exactly_one_and_a_half_times_the_median_is_flagged(): void
    {
        $analyzer = new ShippingCostCohortAnalyzer;

        $atThreshold = $analyzer->outliers(['a' => $this->cohort(['10', '10', '10', '10', '10', '15'])]);
        $belowThreshold = $analyzer->outliers(['a' => $this->cohort(['10', '10', '10', '10', '10', '14.99'])]);

        $this->assertSame([5], array_column($atThreshold, 'sample'));
        $this->assertSame([], $belowThreshold);
    }

    public function test_a_zero_peer_median_never_flags_a_sample(): void
    {
        $outliers = (new ShippingCostCohortAnalyzer)->outliers(['a' => $this->cohort(['0', '0', '0', '0', '0', '5'])]);

        $this->assertSame([], $outliers);
    }

    public function test_cohorts_are_benchmarked_separately_and_report_in_cohort_then_cost_order(): void
    {
        $outliers = (new ShippingCostCohortAnalyzer)->outliers([
            'heavy' => $this->cohort(['90', '30', '30', '30', '30', '30'], 'heavy-'),
            'light' => $this->cohort(['10', '10', '10', '10', '10', '30'], 'light-'),
        ]);

        $this->assertSame(['heavy-0', 'light-5'], array_column($outliers, 'sample'));
    }

    #[TestWith([0, '4'])]
    #[TestWith([5, '3'])]
    public function test_peer_median_with_an_odd_number_of_peers(int $index, string $expected): void
    {
        $costs = array_map(BigDecimal::of(...), ['1', '2', '3', '4', '5', '6']);

        $this->assertSame($expected, (string) (new ShippingCostCohortAnalyzer)->peerMedian($costs, $index));
    }

    #[TestWith([0, '3.500000'])]
    #[TestWith([2, '3.000000'])]
    #[TestWith([4, '2.500000'])]
    public function test_peer_median_with_an_even_number_of_peers(int $index, string $expected): void
    {
        $costs = array_map(BigDecimal::of(...), ['1', '2', '3', '4', '5']);

        $this->assertSame($expected, (string) (new ShippingCostCohortAnalyzer)->peerMedian($costs, $index));
    }

    #[TestWith([0.1, 0])]
    #[TestWith([499.99, 0])]
    #[TestWith([500.0, 500])]
    #[TestWith([1250.0, 1000])]
    public function test_weight_bands_start_on_500_gram_boundaries(float $grams, int $band): void
    {
        $this->assertSame($band, (new ShippingCostCohortAnalyzer)->weightBand($grams));
    }

    /**
     * @param  list<string>  $costs
     * @return list<array{cost: BigDecimal, sample: int|string}>
     */
    private function cohort(array $costs, string $prefix = ''): array
    {
        return array_map(fn (string $cost, int $index): array => ['cost' => BigDecimal::of($cost), 'sample' => $prefix === '' ? $index : $prefix.$index], $costs, array_keys($costs));
    }

    /**
     * @param  list<array{sample: mixed, cost: BigDecimal, peer_median: BigDecimal, peer_count: int}>  $outliers
     * @return list<array{sample: mixed, cost: string, peer_median: string, peer_count: int}>
     */
    private function plain(array $outliers): array
    {
        return array_map(fn (array $outlier): array => [...$outlier, 'cost' => (string) $outlier['cost'], 'peer_median' => (string) $outlier['peer_median']], $outliers);
    }
}
