<?php

namespace Tests\Feature;

use App\Jobs\RunQueuedReport;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportValidationBoundariesTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidReports')]
    public function test_report_input_is_rejected_before_starting_a_run(string $route, array $input, string $field, string $message): void
    {
        [$operator] = $this->userWithStore(true);
        Http::preventStrayRequests();
        Queue::fake([RunQueuedReport::class]);

        $this->actingAs($operator)->post(route($route), $input)->assertSessionHasErrors([$field => $message]);

        $this->assertDatabaseCount('report_runs', 0);
        $this->assertDatabaseCount('run_logs', 0);
        Queue::assertNothingPushed();
    }

    /** @return array<string, array{string, array<string, mixed>, string, string}> */
    public static function invalidReports(): array
    {
        $dates = ['start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $sync = ['mode' => 'shipment', 'order_number' => '1001', 'tare_unit' => 'ounces', 'dim_basis' => 'in_lb'];
        $movement = ['order_number' => '1001', 'acceptance_hours' => 24, 'stale_hours' => 48];
        $financial = ['max_age_days' => 30, 'tolerance' => '0.01'];

        return [
            'catalog boolean' => ['reports.catalog-quality.store', ['include_customs' => 'yes'], 'include_customs', 'The include customs field must be true or false.'],
            'catalog cursor length' => ['reports.catalog-quality.store', ['after' => str_repeat('a', 513)], 'after', 'The after field must not be greater than 512 characters.'],
            'catalog cursor type' => ['reports.catalog-quality.store', ['after' => ['cursor']], 'after', 'The after field must be a string.'],
            'discount below minimum' => ['reports.discount-abuse.store', [...$dates, 'minimum_emails' => 1], 'minimum_emails', 'The minimum emails field must be at least 2.'],
            'discount above maximum' => ['reports.discount-abuse.store', [...$dates, 'minimum_emails' => 101], 'minimum_emails', 'The minimum emails field must not be greater than 100.'],
            'repeat fractional' => ['reports.repeat-refunds.store', [...$dates, 'minimum' => 2.5], 'minimum', 'The minimum field must be an integer.'],
            'repeat below minimum' => ['reports.repeat-refunds.store', [...$dates, 'minimum' => 1], 'minimum', 'The minimum field must be at least 2.'],
            'repeat above maximum' => ['reports.repeat-refunds.store', [...$dates, 'minimum' => 101], 'minimum', 'The minimum field must not be greater than 100.'],
            'sla threshold required' => ['reports.fulfillment-sla.store', $dates, 'threshold', 'The threshold field is required.'],
            'sla threshold fractional' => ['reports.fulfillment-sla.store', [...$dates, 'threshold' => 1.5], 'threshold', 'The threshold field must be an integer.'],
            'sla threshold below' => ['reports.fulfillment-sla.store', [...$dates, 'threshold' => 0], 'threshold', 'The threshold field must be at least 1.'],
            'sla threshold above' => ['reports.fulfillment-sla.store', [...$dates, 'threshold' => 366], 'threshold', 'The threshold field must not be greater than 365.'],
            'partial fulfillment threshold above' => ['reports.partial-fulfillment.store', [...$dates, 'threshold' => 366], 'threshold', 'The threshold field must not be greater than 365.'],
            'operational digest threshold required' => ['reports.operational-digest.store', $dates, 'threshold', 'The threshold field is required.'],
            'shipment age above' => ['reports.shipment-aging.store', ['threshold' => 366], 'threshold', 'The threshold field must not be greater than 365.'],
            'shipment age below' => ['reports.shipment-aging.store', ['threshold' => 0], 'threshold', 'The threshold field must be at least 1.'],
            'gift card days below' => ['reports.gift-cards.store', ['days' => 0], 'days', 'The days field must be at least 1.'],
            'gift card days above' => ['reports.gift-cards.store', ['days' => 3651], 'days', 'The days field must not be greater than 3650.'],
            'margin minimum' => ['reports.shipping-margin.store', [...$dates, 'threshold' => 0], 'threshold', 'The threshold field must be at least 1.'],
            'margin maximum' => ['reports.shipping-margin.store', [...$dates, 'threshold' => 1000001], 'threshold', 'The threshold field must not be greater than 1000000.'],
            'tax negative' => ['reports.tax-audit.store', [...$dates, 'minimum' => -1], 'minimum', 'The minimum field must be at least 0.'],
            'tax above maximum' => ['reports.tax-audit.store', [...$dates, 'minimum' => 1000001], 'minimum', 'The minimum field must not be greater than 1000000.'],
            'invalid payout id' => ['reports.financial-exceptions.store', [...$financial, 'payout_id' => '0'], 'payout_id', 'The payout id field format is invalid.'],
            'payout id too long' => ['reports.financial-exceptions.store', [...$financial, 'payout_id' => str_repeat('1', 21)], 'payout_id', 'The payout id field format is invalid.'],
            'financial cursor too long' => ['reports.financial-exceptions.store', [...$financial, 'after' => str_repeat('x', 513)], 'after', 'The after field must not be greater than 512 characters.'],
            'authorization exposure minimum' => ['reports.authorization-exposure.store', ['days' => 0], 'days', 'The days field must be between 1 and 30.'],
            'authorization exposure maximum' => ['reports.authorization-exposure.store', ['days' => 31], 'days', 'The days field must be between 1 and 30.'],
            'authorization exposure integer' => ['reports.authorization-exposure.store', ['days' => 1.5], 'days', 'The days field must be an integer.'],
            'age below minimum' => ['reports.financial-exceptions.store', [...$financial, 'max_age_days' => 0], 'max_age_days', 'The max age days field must be between 1 and 365.'],
            'age above maximum' => ['reports.financial-exceptions.store', [...$financial, 'max_age_days' => 366], 'max_age_days', 'The max age days field must be between 1 and 365.'],
            'negative tolerance' => ['reports.financial-exceptions.store', [...$financial, 'tolerance' => '-0.01'], 'tolerance', 'The tolerance field format is invalid.'],
            'excess tolerance precision' => ['reports.financial-exceptions.store', [...$financial, 'tolerance' => '0.0000001'], 'tolerance', 'The tolerance field format is invalid.'],
            'adjustment threshold format' => ['reports.financial-exceptions.store', [...$financial, 'adjustment_threshold' => '1e3'], 'adjustment_threshold', 'The adjustment threshold field format is invalid.'],
            'reconciliation malformed number' => ['reports.sales-reconciliation.store', ['order_number' => '1001 OR status:any'], 'order_number', 'The order number field format is invalid.'],
            'reconciliation array' => ['reports.sales-reconciliation.store', ['order_number' => ['1001']], 'order_number', 'The order number field must be a string.'],
            'reconciliation order too long' => ['reports.sales-reconciliation.store', ['order_number' => str_repeat('1', 65)], 'order_number', 'The order number field must not be greater than 64 characters.'],
            'product sync unknown mode' => ['reports.product-sync.store', [...$sync, 'mode' => 'other'], 'mode', 'The selected mode is invalid.'],
            'shipment id is positive' => ['reports.product-sync.store', [...$sync, 'shipment_id' => 0], 'shipment_id', 'The shipment id field must be at least 1.'],
            'shipment order required' => ['reports.product-sync.store', [...$sync, 'order_number' => null], 'order_number', 'The order number field is required when mode is shipment.'],
            'negative tare' => ['reports.product-sync.store', [...$sync, 'tare' => -1], 'tare', 'Package tare must be zero or positive.'],
            'tare above maximum' => ['reports.product-sync.store', [...$sync, 'tare' => 1000001], 'tare', 'The tare field must not be greater than 1000000.'],
            'invalid tare unit' => ['reports.product-sync.store', [...$sync, 'tare_unit' => 'stone'], 'tare_unit', 'The selected tare unit is invalid.'],
            'zero dimensional divisor' => ['reports.product-sync.store', [...$sync, 'dim_divisor' => 0], 'dim_divisor', 'The dim divisor field must be greater than 0.'],
            'dimensional divisor maximum' => ['reports.product-sync.store', [...$sync, 'dim_divisor' => 100001], 'dim_divisor', 'The dim divisor field must not be greater than 100000.'],
            'invalid dimensional basis' => ['reports.product-sync.store', [...$sync, 'dim_basis' => 'meters'], 'dim_basis', 'The selected dim basis is invalid.'],
            'movement acceptance bound' => ['reports.shipment-movement.store', [...$movement, 'acceptance_hours' => 721], 'acceptance_hours', 'The acceptance hours field must be between 1 and 720.'],
            'movement acceptance zero' => ['reports.shipment-movement.store', [...$movement, 'acceptance_hours' => 0], 'acceptance_hours', 'The acceptance hours field must be between 1 and 720.'],
            'movement stale bound' => ['reports.shipment-movement.store', [...$movement, 'stale_hours' => 2161], 'stale_hours', 'The stale hours field must be between 1 and 2160.'],
            'movement stale zero' => ['reports.shipment-movement.store', [...$movement, 'stale_hours' => 0], 'stale_hours', 'The stale hours field must be between 1 and 2160.'],
            'movement invalid order' => ['reports.shipment-movement.store', [...$movement, 'order_number' => '1001 OR 1=1'], 'order_number', 'The order number field format is invalid.'],
        ];
    }

    public function test_packaging_start_date_cannot_be_after_the_implicit_end_date(): void
    {
        $this->travelTo('2026-06-30 12:00:00');
        [$operator] = $this->userWithStore(true);

        $this->actingAs($operator)->get(route('packaging.report', ['from' => '2026-07-01']))
            ->assertSessionHasErrors(['from' => 'The from field must be a date before or equal to today.']);
    }

    public function test_packaging_future_period_is_allowed_when_both_dates_are_explicit(): void
    {
        $this->travelTo('2026-06-30 12:00:00');
        [$operator] = $this->userWithStore(true);

        $this->actingAs($operator)->get(route('packaging.report', ['from' => '2026-07-01', 'to' => '2026-07-02']))
            ->assertOk()->assertSessionHasNoErrors();
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidPackagingFilters')]
    public function test_packaging_rejects_invalid_report_filters(array $input, string $field, string $message): void
    {
        [$operator] = $this->userWithStore(true);

        $this->actingAs($operator)->get(route('packaging.report', $input))->assertSessionHasErrors([$field => $message]);
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function invalidPackagingFilters(): array
    {
        return [
            'from format' => [['from' => '2026-02-30'], 'from', 'The from field must match the format Y-m-d.'],
            'to format' => [['to' => 'tomorrow'], 'to', 'The to field must match the format Y-m-d.'],
            'reversed period' => [['from' => '2026-06-02', 'to' => '2026-06-01'], 'to', 'The to field must be a date after or equal to from.'],
            'material id' => [['material' => 0], 'material', 'The material field must be at least 1.'],
            'location length' => [['location' => str_repeat('x', 81)], 'location', 'The location field must not be greater than 80 characters.'],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('validBoundaryReports')]
    public function test_valid_boundary_values_pass_report_validation(string $route, array $input): void
    {
        [$operator] = $this->userWithStore(true, ['shopify_access_token' => '', 'shipstation_api_key' => '', 'shipstation_api_secret' => '']);
        Http::preventStrayRequests();
        Queue::fake([RunQueuedReport::class]);

        $this->actingAs($operator)->post(route($route), $input)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('report_runs', 0);
        Queue::assertNothingPushed();
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function validBoundaryReports(): array
    {
        $dates = ['start_date' => '2026-06-01', 'end_date' => '2026-06-01'];

        return [
            'discount minimum' => ['reports.discount-abuse.store', [...$dates, 'minimum_emails' => 2]],
            'discount maximum' => ['reports.discount-abuse.store', [...$dates, 'minimum_emails' => 100]],
            'repeat maximum' => ['reports.repeat-refunds.store', [...$dates, 'minimum' => 100]],
            'sla maximum' => ['reports.fulfillment-sla.store', [...$dates, 'threshold' => 365]],
            'partial fulfillment minimum' => ['reports.partial-fulfillment.store', [...$dates, 'threshold' => 1]],
            'shipment age minimum' => ['reports.shipment-aging.store', ['threshold' => 1]],
            'gift card days maximum' => ['reports.gift-cards.store', ['days' => 3650]],
            'margin minimum' => ['reports.shipping-margin.store', [...$dates, 'threshold' => 1]],
            'tax zero' => ['reports.tax-audit.store', [...$dates, 'minimum' => 0]],
            'financial precision' => ['reports.financial-exceptions.store', ['max_age_days' => 365, 'tolerance' => '0.000001', 'payout_id' => '1']],
            'authorization exposure default' => ['reports.authorization-exposure.store', []],
            'authorization exposure maximum' => ['reports.authorization-exposure.store', ['days' => 30]],
            'product sync zero tare' => ['reports.product-sync.store', ['mode' => 'catalog', 'tare' => 0, 'tare_unit' => 'ounces', 'dim_basis' => 'in_lb']],
            'movement bounds' => ['reports.shipment-movement.store', ['order_number' => '#1001', 'acceptance_hours' => 720, 'stale_hours' => 2160]],
            'inventory forecast has no input' => ['reports.inventory-forecast.store', []],
            'inventory oversell has no input' => ['reports.inventory-oversell.store', []],
            'product completeness has no input' => ['reports.product-completeness.store', []],
            'zombie products has no input' => ['reports.zombie-products.store', []],
            'shipment movement monitor has no input' => ['reports.shipment-movement-monitor.store', []],
        ];
    }
}
