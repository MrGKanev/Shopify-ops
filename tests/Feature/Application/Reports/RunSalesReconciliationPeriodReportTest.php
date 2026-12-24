<?php

namespace Tests\Feature\Application\Reports;

use App\Application\Reports\RunSalesReconciliationPeriodReport;
use App\Integrations\Shopify\Contracts\ShopifyTransport;
use App\Models\Store;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\Support\SalesReconciliationFixtures;
use Tests\TestCase;

class RunSalesReconciliationPeriodReportTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SalesReconciliationFixtures;

    /** @var list<array{string, array<string, mixed>}> every Shopify operation the report sent, with its variables */
    private array $calls = [];

    public function test_repeated_candidate_orders_are_not_counted_and_the_period_is_marked_partial(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $this->fakeShopify(fn (string $name, array $response): array => $name === 'ReconciliationPeriodOrders'
            ? $this->candidates('UTC', [self::ORDER_GID, self::ORDER_GID])
            : $response);

        $result = app(RunSalesReconciliationPeriodReport::class)->handle($store, '2026-10-01', '2026-10-01');

        $this->assertTrue($result->truncated);
        $this->assertSame(['The Shopify order candidate search was unavailable.'], $result->meta['notes']);
        $this->assertSame(0, $result->scanned);
        $this->assertNotContains('order', array_column($result->rows, 'source'));
        $this->assertSame(0, $this->callCount('ReconciliationOrder'));
        $this->assertSame(['balance', 'balance', 'balance'], array_column($result->rows, 'source'));
    }

    public function test_a_stale_store_timezone_is_replaced_by_the_shopify_timezone_for_every_period_boundary(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $this->fakeShopify(fn (string $name, array $response): array => $name === 'ReconciliationPeriodOrders' ? $this->candidates('Europe/Sofia', []) : $response);

        $result = app(RunSalesReconciliationPeriodReport::class)->handle($store, '2026-10-01', '2026-10-01');

        $this->assertSame('Europe/Sofia', $result->meta['timezone']);
        $this->assertSame([
            "status:any updated_at:>='2026-10-01T00:00:00Z'",
            "status:any updated_at:>='2026-09-30T21:00:00Z'",
        ], $this->queries('ReconciliationPeriodOrders'));
        $this->assertSame(["processed_at:>='2026-09-30T21:00:00Z' processed_at:<'2026-10-01T21:00:00Z'"], $this->queries('FinancialPayoutTransactions'));
        $this->assertSame(["issued_at:>='2026-09-30T21:00:00Z' issued_at:<'2026-10-01T21:00:00Z'"], $this->queries('FinancialPayouts'));
    }

    public function test_candidate_orders_are_read_without_their_payment_ledger_so_fees_are_counted_once(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $this->fakeShopify();

        $result = app(RunSalesReconciliationPeriodReport::class)->handle($store, '2026-10-01', '2026-10-01');

        $this->assertFalse($result->truncated);
        $this->assertSame(1, $result->scanned);
        $this->assertSame(1, $this->callCount('FinancialPayoutTransactions'));
        $this->assertSame(['balance|CHARGE · amount', 'balance|CHARGE · fee', 'balance|CHARGE · net', 'order|payment_received', 'order|sale'], array_map(fn (array $row): string => $row['source'].'|'.$row['event'], $result->rows));
        $this->assertSame(['3.00'], array_column(array_filter($result->meta['totals'], fn (array $total): bool => $total['event'] === 'CHARGE · fee'), 'amount'));
    }

    public function test_an_unreadable_candidate_order_keeps_the_others_and_marks_the_period_partial(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $this->fakeShopify(function (string $name, array $response, array $variables): array {
            if ($name === 'ReconciliationPeriodOrders') {
                return $this->candidates('UTC', ['gid://shopify/Order/2', self::ORDER_GID]);
            }
            if ($name === 'ReconciliationOrder' && $variables['id'] === 'gid://shopify/Order/2') {
                throw new RuntimeException('Shopify 503');
            }

            return $response;
        });

        $result = app(RunSalesReconciliationPeriodReport::class)->handle($store, '2026-10-01', '2026-10-01');

        $this->assertTrue($result->truncated);
        $this->assertSame(['Some candidate orders could not be reconciled.'], $result->meta['notes']);
        $this->assertSame(1, $result->scanned);
        $this->assertSame(['#1001'], array_values(array_unique(array_filter(array_column($result->rows, 'order'), fn (string $order): bool => $order !== ''))));
        $this->assertContains('order', array_column($result->rows, 'source'));
    }

    public function test_test_records_and_records_without_a_usable_date_or_amount_stay_out_of_the_totals(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $valid = $this->ledgerEntry('1', 'CHARGE', '11', '100.00', '3.00', '97.00');
        $this->fakeShopify(fn (string $name, array $response): array => match ($name) {
            'ReconciliationPeriodOrders' => $this->candidates('UTC', []),
            'FinancialPayoutTransactions' => $this->balance([
                $valid,
                [...$this->ledgerEntry('2', 'CHARGE', '12', '500.00', '5.00', '495.00'), 'test' => true],
                [...$this->ledgerEntry('3', 'CHARGE', '13', '40.00', '1.00', '39.00'), 'transactionDate' => null],
                [...$this->ledgerEntry('4', 'CHARGE', '14', '60.00', '2.00', '58.00'), 'fee' => $this->money('2.00', 'eur')],
            ]),
            default => $response,
        });

        $result = app(RunSalesReconciliationPeriodReport::class)->handle($store, '2026-10-01', '2026-10-01');

        $this->assertTrue($result->truncated);
        $this->assertSame([
            'Some Shopify Payments records had no usable event date.',
            'Some Shopify Payments amounts or currencies could not be confirmed.',
        ], $result->meta['notes']);
        $this->assertSame([
            'CHARGE · amount' => '160.00',
            'CHARGE · fee' => '3.00',
            'CHARGE · net' => '155.00',
        ], array_column($result->meta['totals'], 'amount', 'event'));
    }

    public function test_balance_events_repeated_across_pages_are_dropped_instead_of_double_counted(): void
    {
        $store = Store::factory()->create(['shopify_timezone' => 'UTC']);
        $entry = $this->ledgerEntry('1', 'CHARGE', '11', '100.00', '3.00', '97.00');
        $this->fakeShopify(fn (string $name, array $response, array $variables): array => match ($name) {
            'ReconciliationPeriodOrders' => $this->candidates('UTC', []),
            'FinancialPayoutTransactions' => $this->balance([$entry], $variables['after'] === null ? 'page-2' : null),
            'FinancialPayouts' => ['data' => ['shopifyPaymentsAccount' => ['payouts' => ['nodes' => [$this->payoutRecord('77', '2026-10-01T13:00:00Z')], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]],
            default => $response,
        });

        $result = app(RunSalesReconciliationPeriodReport::class)->handle($store, '2026-10-01', '2026-10-01');

        $this->assertTrue($result->truncated);
        $this->assertSame(['Shopify Payments balance events could not be read completely.'], $result->meta['notes']);
        $this->assertSame(['payout'], array_column($result->rows, 'source'));
        $this->assertSame(2, $this->callCount('FinancialPayoutTransactions'));
    }

    /**
     * Fakes Shopify for one Shopify Payments order sold on 1 October, recording every call.
     *
     * @param  (Closure(string, array<string, mixed>, array<string, mixed>): array<string, mixed>)|null  $change
     */
    private function fakeShopify(?Closure $change = null): void
    {
        $data = $this->collected();
        $page = fn (array $nodes): array => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]];
        $responses = [
            'ReconciliationPeriodOrders' => $this->candidates('UTC', [self::ORDER_GID]),
            'ReconciliationOrder' => ['data' => ['order' => $data['order']]],
            'ReconciliationAgreements' => ['data' => ['order' => ['agreements' => $page($data['agreements'])]]],
            'OrderReturns' => ['data' => ['order' => ['returns' => $page([])]]],
            'FinancialPayoutTransactions' => $this->balance([$this->ledgerEntry('1', 'CHARGE', '11', '100.00', '3.00', '97.00')]),
            'FinancialPayouts' => ['data' => ['shopifyPaymentsAccount' => ['payouts' => $page([])]]],
        ];
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->andReturnUsing(function (Store $store, string $query, array $variables = []) use ($responses, $change): array {
            preg_match('/query (\w+)\(/', $query, $name);
            $this->calls[] = [$name[1], $variables];
            $response = $responses[$name[1]] ?? throw new RuntimeException('Unexpected query '.$name[1]);

            return $change === null ? $response : $change($name[1], $response, $variables);
        });
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function candidates(string $timezone, array $ids): array
    {
        return ['data' => ['shop' => ['ianaTimezone' => $timezone], 'orders' => ['nodes' => array_map(fn (string $id): array => ['id' => $id], $ids), 'pageInfo' => ['hasNextPage' => false]]]];
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    private function balance(array $entries, ?string $next = null): array
    {
        return ['data' => ['shopifyPaymentsAccount' => ['balanceTransactions' => ['nodes' => $entries, 'pageInfo' => ['hasNextPage' => $next !== null, 'endCursor' => $next]]]]];
    }

    private function callCount(string $operation): int
    {
        return count(array_filter($this->calls, fn (array $call): bool => $call[0] === $operation));
    }

    /** @return list<string> */
    private function queries(string $operation): array
    {
        return array_values(array_map(fn (array $call): string => $call[1]['query'], array_filter($this->calls, fn (array $call): bool => $call[0] === $operation)));
    }
}
