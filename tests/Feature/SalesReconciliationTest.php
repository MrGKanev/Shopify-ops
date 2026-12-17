<?php

namespace Tests\Feature;

use App\Integrations\Shopify\Contracts\ShopifyTransport;
use App\Integrations\Shopify\ShopifyOrderReconciliation;
use App\Models\Store;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\SalesReconciliationFixtures;
use Tests\TestCase;
use UnexpectedValueException;

class SalesReconciliationTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SalesReconciliationFixtures;

    public function test_form_does_not_call_shopify_or_create_runs(): void
    {
        [$operator] = $this->userWithStore(true);
        $this->mock(ShopifyOrderReconciliation::class)->shouldNotReceive('collect');

        $this->actingAs($operator)->get(route('reports.sales-reconciliation'))->assertOk()->assertSeeText('Sales to Payments Reconciliation');

        $this->assertDatabaseCount('report_runs', 0);
        Http::assertNothingSent();
    }

    public function test_guests_and_read_only_users_cannot_run_or_export(): void
    {
        foreach (['reports.sales-reconciliation.store', 'reports.sales-reconciliation.export'] as $route) {
            $this->post(route($route), ['order_number' => '1001'])->assertRedirect(route('login'));
        }
        [$viewer] = $this->userWithStore();
        foreach (['reports.sales-reconciliation.store', 'reports.sales-reconciliation.export'] as $route) {
            $this->actingAs($viewer)->post(route($route), ['order_number' => '1001'])->assertForbidden();
        }
    }

    public function test_invalid_order_number_and_missing_credentials_prevent_calls(): void
    {
        [$operator] = $this->userWithStore(true, ['shopify_access_token' => '']);
        $this->mock(ShopifyOrderReconciliation::class)->shouldNotReceive('collect');

        $this->actingAs($operator)->post(route('reports.sales-reconciliation.store'), ['order_number' => '1 OR name:*'])->assertSessionHasErrors('order_number');
        $this->post(route('reports.sales-reconciliation.store'), ['order_number' => '1001'])->assertSeeText('credentials are incomplete');
        $this->post(route('reports.sales-reconciliation.export'), ['order_number' => '1001'])->assertSessionHasErrors('export');

        $this->assertDatabaseCount('report_runs', 0);
    }

    public function test_report_shows_the_bridge_for_the_active_store_and_escapes_source_text(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $data = $this->collected();
        $data['order']['transactions'][] = $this->payment('12', 'REFUND', '100.00', '2026-10-09T09:00:00Z', '<script>alert(1)</script>');
        $this->mock(ShopifyOrderReconciliation::class)->shouldReceive('collect')->once()->withArgs(fn (Store $selected, string $number): bool => $selected->is($store) && $number === '1001')->andReturn($data);

        $this->actingAs($operator)->post(route('reports.sales-reconciliation.store'), ['order_number' => '#1001'])
            ->assertOk()->assertSeeText('Sales and settlement bridge')->assertSeeText('Payment received')->assertSeeText('Unsettled difference')
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->assertDatabaseHas('report_runs', ['store_id' => $store->id, 'tool' => 'sales_reconciliation', 'status' => 'completed']);
    }

    public function test_review_marks_one_finding_and_changed_evidence_is_open_again(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        [$other] = $this->userWithStore(true);
        $data = $this->collected();
        $data['order']['transactions'][] = $this->payment('12', 'CAPTURE', '10.00', '2026-10-10T09:00:00Z', status: 'PENDING');
        $data['order']['transactions'][] = $this->payment('13', 'CAPTURE', '25.00', '2026-10-10T09:00:00Z', status: 'PENDING');
        $changed = $data;
        $changed['order']['transactions'][1]['amountSet']['presentmentMoney']['amount'] = '12.00';
        $this->mock(ShopifyOrderReconciliation::class)->shouldReceive('collect')->twice()->andReturn($data, $changed);

        $url = route('reports.sales-reconciliation.store');
        $result = $this->actingAs($operator)->post($url, ['order_number' => '1001'])->assertOk();
        $fingerprints = $result->viewData('fingerprints');
        $first = $fingerprints[array_search('gid://shopify/OrderTransaction/12', array_column($result->viewData('result')->rows, 'reference'), true)];
        $second = $fingerprints[array_search('gid://shopify/OrderTransaction/13', array_column($result->viewData('result')->rows, 'reference'), true)];
        $run = $store->reportRuns()->sole();
        $review = route('sales-reconciliation.reviews.store');
        $input = ['report_run' => $run->id, 'finding' => $first];
        $this->actingAs($other)->post($review, $input)->assertNotFound();
        $this->actingAs($operator)->post($review, [...$input, 'finding' => str_repeat('a', 64)])->assertNotFound();
        $savedUrl = route('reports.sales-reconciliation.result', ['report_run' => $run->id, 'order_number' => '1001']);
        $this->post($review, $input)->assertRedirect($savedUrl);
        $this->post($review, [...$input, 'finding' => $second])->assertRedirect($savedUrl);
        $this->get($savedUrl)->assertOk()->assertViewHas('reviewed', fn (array $reviewed): bool => isset($reviewed[$first], $reviewed[$second]));

        $this->post($url, ['order_number' => '1001'])->assertOk()
            ->assertViewHas('reviewed', fn (array $reviewed): bool => ! isset($reviewed[$first]) && isset($reviewed[$second]));
        $this->assertDatabaseCount('sales_reconciliation_reviews', 2);
    }

    public function test_event_period_uses_event_dates_for_older_orders_balance_records_and_payouts(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        $data = $this->collected();
        $data['order']['transactions'][] = $this->payment('12', 'REFUND', '20.00', '2026-10-09T21:15:00Z');
        $orders = $this->mock(ShopifyOrderReconciliation::class);
        $orders->shouldReceive('periodCandidates')->once()->andReturn(['timezone' => 'Europe/Sofia', 'orders' => [self::ORDER_GID], 'truncated' => true]);
        $orders->shouldReceive('historicalOrder')->once()->withArgs(fn (Store $selected, string $id, string $timezone): bool => $selected->is($store) && $id === self::ORDER_GID && $timezone === 'Europe/Sofia')->andReturn($data);
        $transport = $this->mock(ShopifyTransport::class);
        $connection = fn (array $nodes): array => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => false]];
        $period = "processed_at:>='2026-10-09T21:00:00Z' processed_at:<'2026-10-10T21:00:00Z'";
        $transport->shouldReceive('graphql')->once()->withArgs(fn (Store $selected, string $query, array $variables): bool => $selected->is($store) && str_contains($query, 'FinancialPayoutTransactions') && $variables['query'] === $period)
            ->andReturn(['data' => ['shopifyPaymentsAccount' => ['balanceTransactions' => $connection([
                $this->ledgerEntry('2', 'REFUND', '12', '-20.00', '0.00', '-20.00', at: '2026-10-09T21:15:00Z'),
                $this->ledgerEntry('3', 'CHARGE', '13', '5.00', '0.00', '5.00', at: '2026-10-10T21:00:00Z'),
            ])]]]);
        $transport->shouldReceive('graphql')->once()->withArgs(fn (Store $selected, string $query, array $variables): bool => $selected->is($store) && str_contains($query, 'FinancialPayouts') && str_starts_with($variables['query'], 'issued_at:'))
            ->andReturn(['data' => ['shopifyPaymentsAccount' => ['payouts' => $connection([$this->payoutRecord('77', '2026-10-10T13:00:00Z')])]]]);

        $response = $this->actingAs($operator)->post(route('reports.sales-reconciliation-period.store'), [
            'start_date' => '2026-10-10', 'end_date' => '2026-10-10',
        ])->assertOk()->assertSeeText('The order candidate scan reached its 10-order limit.');
        $result = $response->viewData('period');
        $this->assertTrue($result->truncated);
        $this->assertSame(['balance', 'balance', 'balance', 'order', 'payout'], array_column($result->rows, 'source'));
        $this->assertSame(['2026-10-10'], array_values(array_unique(array_column($result->rows, 'date'))));
        $this->assertSame('refund_paid', $result->rows[3]['event']);
        $this->assertCount(5, $result->meta['totals']);
    }

    public function test_csv_export_contains_the_bridge_and_neutralizes_formulas_without_scanning_twice(): void
    {
        [$operator] = $this->userWithStore(true);
        $data = $this->collected();
        $data['order']['name'] = '=HYPERLINK("bad")';
        $data['order']['transactions'][0]['gateway'] = '=cmd';
        $this->mock(ShopifyOrderReconciliation::class)->shouldReceive('collect')->once()->andReturn($data);
        $this->actingAs($operator)->post(route('reports.sales-reconciliation.store'), ['order_number' => '1001'])->assertOk();

        $csv = $this->post(route('reports.sales-reconciliation.export'), ['order_number' => '1001'])->assertDownload('sales-reconciliation-1001.csv')->streamedContent();

        $this->assertStringContainsString('"Event date",Currency,Amount', $csv);
        $this->assertStringContainsString('bridge,sale,2026-10-01,EUR,100.00', $csv);
        $this->assertStringContainsString('summary,difference', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'=cmd", $csv);
    }

    public function test_unknown_orders_and_api_failures_are_explained_safely(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $this->mock(ShopifyOrderReconciliation::class)->shouldReceive('collect')->andReturnUsing(function (Store $selected, string $number): array {
            if ($number === '404') {
                return [...$this->collected(), 'order' => null];
            }
            throw new RuntimeException('private-access-token');
        });

        $this->actingAs($operator)->post(route('reports.sales-reconciliation.store'), ['order_number' => '404'])->assertOk()->assertSeeText('No order with this number was found.');
        $this->post(route('reports.sales-reconciliation.export'), ['order_number' => '404'])->assertSessionHasErrors('export');
        $this->post(route('reports.sales-reconciliation.store'), ['order_number' => '500'])->assertOk()->assertSeeText('could not be completed')->assertDontSeeText('private-access-token');
        $this->post(route('reports.sales-reconciliation.export'), ['order_number' => '501'])->assertSessionHasErrors('export');

        $this->assertDatabaseHas('report_runs', ['store_id' => $store->id, 'status' => 'failed']);
    }

    public function test_interface_is_translated_to_bulgarian(): void
    {
        [$operator] = $this->userWithStore(true);
        $this->mock(ShopifyOrderReconciliation::class)->shouldReceive('collect')->once()->andReturn($this->collected());
        app()->setLocale('bg');

        $this->actingAs($operator)->post(route('reports.sales-reconciliation.store'), ['order_number' => '1001'])
            ->assertOk()->assertSeeText('Равнение на продажби и плащания')->assertSeeText('Получено плащане')->assertSeeText('Такса за плащане');
    }

    public function test_collector_reads_all_sources_and_matches_ledger_entries_by_identity(): void
    {
        $other = [...$this->ledgerEntry('2', 'CHARGE', '999', '5.00', '0.00', '5.00'), 'associatedOrder' => ['id' => 'gid://shopify/Order/2']];
        $this->fakeShopify([$this->ledgerEntry('1', 'CHARGE', '11', '100.00', '3.00', '97.00'), $other]);

        $data = app(ShopifyOrderReconciliation::class)->collect(Store::factory()->make(), '1001');

        $this->assertTrue($data['sales_complete'] && $data['transactions_complete'] && $data['returns_complete'] && $data['balance_complete']);
        $this->assertCount(1, $data['agreements']);
        $this->assertCount(1, $data['balance']);
        $this->assertSame('PAID', $data['payouts']['77']['status']);
        $this->assertSame([], $data['notes']);
    }

    public function test_collector_keeps_the_order_when_payments_are_unavailable(): void
    {
        $this->fakeShopify(null);

        $data = app(ShopifyOrderReconciliation::class)->collect(Store::factory()->make(), '1001');

        $this->assertNotNull($data['order']);
        $this->assertFalse($data['balance_complete']);
        $this->assertSame(['Shopify Payments ledger could not be read; fees and payouts are unverified.'], $data['notes']);
    }

    public function test_collector_ignores_partial_name_matches_and_rejects_ambiguous_ones(): void
    {
        $order = [...$this->collected()['order'], 'name' => '#10010'];
        $response = fn (array $nodes): array => ['data' => ['shop' => ['ianaTimezone' => 'UTC'], 'orders' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => false]]]];
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->twice()->andReturn($response([$order]), $response([[...$order, 'name' => '#1001'], [...$order, 'name' => '1001']]));
        $collector = app(ShopifyOrderReconciliation::class);

        $this->assertNull($collector->collect(Store::factory()->make(), '1001')['order']);
        $this->expectException(UnexpectedValueException::class);
        $collector->collect(Store::factory()->make(), '1001');
    }

    /** @return array<string, array{string, string, string}> */
    public static function truncations(): array
    {
        return [
            'transaction limit reached' => ['ReconciliationOrder', 'transactions_complete', 'Payment transaction or refund coverage was truncated.'],
            'more sales than one page' => ['ReconciliationAgreements', 'sales_complete', 'Sales record coverage was truncated.'],
            'ledger page cap' => ['FinancialPayoutTransactions', 'balance_complete', 'Shopify Payments ledger coverage was truncated; fees and payouts may be missing.'],
        ];
    }

    #[DataProvider('truncations')]
    public function test_collector_marks_truncated_sources_incomplete(string $query, string $flag, string $note): void
    {
        $this->fakeShopify([], function (string $name, array $response, int $call) use ($query): array {
            if ($name !== $query) {
                return $response;
            }
            if ($name === 'ReconciliationOrder') {
                $response['data']['order']['transactions'] = array_fill(0, 100, $response['data']['order']['transactions'][0]);
            } elseif ($name === 'ReconciliationAgreements') {
                $response['data']['order']['agreements']['nodes'][0]['sales']['pageInfo']['hasNextPage'] = true;
            } else {
                $response['data']['shopifyPaymentsAccount']['balanceTransactions']['pageInfo'] = ['hasNextPage' => true, 'endCursor' => 'cursor-'.$call];
            }

            return $response;
        });

        $data = app(ShopifyOrderReconciliation::class)->collect(Store::factory()->make(), '1001');

        $this->assertFalse($data[$flag]);
        $this->assertContains($note, $data['notes']);
    }

    /** @return array<string, array{string, string, string}> */
    public static function unreadableSources(): array
    {
        return [
            'returns' => ['OrderReturns', 'returns_complete', 'Return records could not be read; check the read_returns permission.'],
            'payout details' => ['FinancialPayouts', 'payouts', 'Some payout details could not be read.'],
        ];
    }

    #[DataProvider('unreadableSources')]
    public function test_collector_keeps_the_rest_when_one_source_is_unreadable(string $query, string $key, string $note): void
    {
        $this->fakeShopify([$this->ledgerEntry('1', 'CHARGE', '11', '100.00', '3.00', '97.00')], fn (string $name, array $response): array => $name === $query ? throw new RuntimeException('denied') : $response);

        $data = app(ShopifyOrderReconciliation::class)->collect(Store::factory()->make(), '1001');

        $this->assertEmpty($data[$key]);
        $this->assertSame([$note], $data['notes']);
        $this->assertCount(1, $data['balance']);
    }

    public function test_collector_stops_when_sales_pagination_does_not_advance(): void
    {
        $this->fakeShopify([], function (string $name, array $response): array {
            if ($name === 'ReconciliationAgreements') {
                $response['data']['order']['agreements']['pageInfo'] = ['hasNextPage' => true, 'endCursor' => null];
            }

            return $response;
        });

        $this->expectException(UnexpectedValueException::class);
        app(ShopifyOrderReconciliation::class)->collect(Store::factory()->make(), '1001');
    }

    public function test_collector_rejects_an_order_number_that_could_change_the_search(): void
    {
        $this->mock(ShopifyTransport::class)->shouldNotReceive('graphql');

        $this->expectException(UnexpectedValueException::class);
        app(ShopifyOrderReconciliation::class)->collect(Store::factory()->make(), '1001 OR name:*');
    }

    /** @param list<array<string, mixed>>|null $ledger null makes Shopify Payments unavailable */
    private function fakeShopify(?array $ledger, ?Closure $change = null): void
    {
        $data = $this->collected();
        $page = fn (array $nodes): array => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]];
        $respond = fn (string $query): array => match (true) {
            str_contains($query, 'query ReconciliationOrderSearch(') => ['data' => ['shop' => ['ianaTimezone' => 'UTC'], 'orders' => $page([$data['order']])]],
            str_contains($query, 'query ReconciliationOrder(') => ['data' => ['order' => $data['order']]],
            str_contains($query, 'query ReconciliationAgreements(') => ['data' => ['order' => ['agreements' => $page($data['agreements'])]]],
            str_contains($query, 'query OrderReturns(') => ['data' => ['order' => ['returns' => $page([])]]],
            str_contains($query, 'query FinancialPayoutTransactions(') => ['data' => ['shopifyPaymentsAccount' => $ledger === null ? null : ['balanceTransactions' => $page($ledger)]]],
            str_contains($query, 'query FinancialPayouts(') => ['data' => ['shopifyPaymentsAccount' => ['payouts' => $page([$data['payouts']['77']])]]],
            default => throw new RuntimeException('Unexpected query.'),
        };
        $calls = 0;
        $this->mock(ShopifyTransport::class)->shouldReceive('graphql')->andReturnUsing(function (Store $store, string $query) use ($respond, $change, &$calls): array {
            preg_match('/query (\w+)\(/', $query, $name);
            $response = $respond($query);

            return $change === null ? $response : $change($name[1], $response, ++$calls);
        });
    }
}
