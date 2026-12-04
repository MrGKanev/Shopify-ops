<?php

namespace Tests\Unit\Domain\Reports;

use App\Domain\Reports\AuthorizationExposureAnalyzer;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuthorizationExposureAnalyzerTest extends TestCase
{
    public function test_verified_expiry_decides_expired_expiring_and_not_yet_due_regardless_of_order_age(): void
    {
        $result = $this->analyze([
            $this->order('#1', [$this->authorization('a', expires: '2026-10-27T12:00:00Z')], ['createdAt' => '2026-10-27T00:00:00Z']),
            $this->order('#2', [$this->authorization('b', expires: '2026-10-30T12:00:00Z')]),
            $this->order('#3', [$this->authorization('c', expires: '2026-11-20T12:00:00Z')], ['createdAt' => '2026-09-01T00:00:00Z']),
        ]);

        $this->assertSame([['#1', 'expired'], ['#2', 'expiring']], array_map(fn (array $row): array => [$row['order_number'], $row['state']], $result['rows']));
        $this->assertSame(1, $result['covered']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function renewals(): array
    {
        return [
            'linked to the old authorization' => [['parentTransaction' => ['id' => 'old']]],
            'unlinked but covering the capturable total' => [[]],
        ];
    }

    /** @param array<string, mixed> $link */
    #[DataProvider('renewals')]
    public function test_a_renewed_authorization_supersedes_the_old_expiry(array $link): void
    {
        $result = $this->analyze([$this->order('#1', [
            $this->authorization('old', expires: '2026-10-27T00:00:00Z', processed: '2026-10-20T00:00:00Z'),
            [...$this->authorization('new', expires: '2026-11-20T00:00:00Z', processed: '2026-10-26T00:00:00Z'), ...$link],
        ])]);

        $this->assertSame([], $result['rows']);
        $this->assertSame(1, $result['covered']);
    }

    public function test_an_additional_authorization_does_not_hide_one_that_is_still_needed(): void
    {
        $result = $this->analyze([$this->order('#1', [
            $this->authorization('first', '100.00', expires: '2026-10-29T00:00:00Z', processed: '2026-10-20T00:00:00Z'),
            $this->authorization('extra', '20.00', expires: '2026-11-20T00:00:00Z', processed: '2026-10-26T00:00:00Z'),
        ], ['totalCapturableSet' => $this->money('120.00')])]);

        $this->assertCount(1, $result['rows']);
        $this->assertSame(['first', '100.00'], [$result['rows'][0]['transaction_id'], $result['rows'][0]['amount']]);
    }

    public function test_a_different_currency_cannot_prove_an_old_authorization_was_replaced(): void
    {
        $result = $this->analyze([$this->order('#1', [
            $this->authorization('old', '100.00', expires: '2026-10-27T00:00:00Z', processed: '2026-10-20T00:00:00Z'),
            $this->authorization('new', '100.00', expires: '2026-11-20T00:00:00Z', processed: '2026-10-26T00:00:00Z', currency: 'EUR'),
        ], ['totalCapturableSet' => $this->money('100.00')])]);

        $this->assertSame(['old'], array_column($result['rows'], 'transaction_id'));
        $this->assertSame(['expired'], array_column($result['rows'], 'state'));
    }

    public function test_an_unknown_new_authorization_amount_cannot_hide_an_old_one(): void
    {
        $new = $this->authorization('new', expires: '2026-11-20T00:00:00Z', processed: '2026-10-26T00:00:00Z');
        $new['amountSet'] = null;
        $result = $this->analyze([$this->order('#1', [
            $this->authorization('old', expires: '2026-10-27T00:00:00Z'),
            $new,
        ])]);

        $this->assertSame(['old', 'new'], array_column($result['rows'], 'transaction_id'));
        $this->assertSame(['expired', 'unverified'], array_column($result['rows'], 'state'));
    }

    public function test_missing_capturable_total_does_not_hide_an_old_authorization(): void
    {
        $result = $this->analyze([$this->order('#1', [
            $this->authorization('old', expires: '2026-10-27T00:00:00Z'),
            $this->authorization('new', expires: '2026-11-20T00:00:00Z', processed: '2026-10-26T00:00:00Z'),
        ], ['totalCapturableSet' => null])]);

        $this->assertSame(['old'], array_column($result['rows'], 'transaction_id'));
        $this->assertSame(['expired'], array_column($result['rows'], 'state'));
    }

    public function test_partial_captures_leave_the_remaining_amount(): void
    {
        $unsettled = $this->analyze([$this->order('#1', [
            [...$this->authorization('a', '100.00'), 'totalUnsettledSet' => $this->money('59.90')],
            $this->capture('a', '40.10'),
        ])]);
        $derived = $this->analyze([$this->order('#2', [
            $this->authorization('a', '100.00'),
            $this->capture('a', '30.10'),
            $this->capture('a', '10.00'),
            $this->capture('a', '25.00', 'FAILURE'),
        ])]);
        $released = $this->analyze([$this->order('#3', [
            [...$this->authorization('a', '100.00'), 'multiCapturable' => false],
            $this->capture('a', '40.00'),
        ], ['totalOutstandingSet' => $this->money('60.00'), 'totalCapturableSet' => $this->money('0.0')])]);

        $this->assertSame('59.90', $unsettled['rows'][0]['amount']);
        $this->assertSame('59.90', $derived['rows'][0]['amount']);
        $this->assertContains('capture_failed', $derived['rows'][0]['notes']);
        $this->assertSame(['uncovered', '60.00'], [$released['rows'][0]['state'], $released['rows'][0]['amount']]);
    }

    public function test_a_pending_capture_is_marked_and_a_fully_captured_order_is_quiet(): void
    {
        $result = $this->analyze([
            $this->order('#1', [$this->authorization('a'), $this->capture('a', '100.00', 'PENDING')]),
            $this->order('#2', [$this->authorization('b'), $this->capture('b', '100.00')], ['totalOutstandingSet' => $this->money('0.0')]),
        ]);

        $this->assertCount(1, $result['rows']);
        $this->assertContains('capture_pending', $result['rows'][0]['notes']);
        $this->assertContains('no_successful_capture', $result['rows'][0]['notes']);
    }

    public function test_voided_authorizations_are_not_exposure(): void
    {
        $result = $this->analyze([$this->order('#1', [
            $this->authorization('a'),
            ['id' => 'v', 'kind' => 'VOID', 'status' => 'SUCCESS', 'gateway' => 'shopify_payments', 'parentTransaction' => ['id' => 'a']],
        ])]);

        $this->assertSame(['uncovered'], array_column($result['rows'], 'state'));
    }

    public function test_unknown_gateway_data_stays_unverified(): void
    {
        $result = $this->analyze([
            $this->order('#1', [$this->authorization('a', expires: null, gateway: 'mystery')]),
            $this->order('#2', []),
            $this->order('#3', [[...$this->authorization('c'), 'status' => 'UNKNOWN']]),
            $this->order('#4', [[...$this->authorization('d'), 'amountSet' => null]]),
        ]);

        $this->assertSame(['unverified', 'unverified', 'unverified', 'unverified'], array_column($result['rows'], 'state'));
        $this->assertEqualsCanonicalizing(['no_expiry', 'no_authorization_data', 'authorization_pending', 'unknown_amount'], array_column($result['rows'], 'reason'));
    }

    public function test_fulfilled_orders_without_a_successful_capture_are_flagged(): void
    {
        $result = $this->analyze([
            $this->order('#1', [$this->authorization('a', expires: '2026-11-20T00:00:00Z')], ['displayFulfillmentStatus' => 'FULFILLED']),
            $this->order('#2', [$this->authorization('b', expires: '2026-11-20T00:00:00Z'), $this->capture('b', '40.00')], ['displayFulfillmentStatus' => 'FULFILLED']),
        ]);

        $this->assertSame([['#1', 'shipped_uncaptured']], array_map(fn (array $row): array => [$row['order_number'], $row['state']], $result['rows']));
    }

    public function test_manual_payments_terms_and_gift_cards_are_not_blanket_flagged(): void
    {
        $fulfilled = ['displayFulfillmentStatus' => 'FULFILLED', 'displayFinancialStatus' => 'PARTIALLY_PAID', 'totalCapturableSet' => $this->money('0.0')];
        $result = $this->analyze([
            $this->order('#cod', [['id' => 'm', 'kind' => 'SALE', 'status' => 'PENDING', 'gateway' => 'Cash on Delivery (COD)', 'manualPaymentGateway' => true]], $fulfilled),
            $this->order('#terms', [], [...$fulfilled, 'paymentTerms' => ['id' => 'gid://shopify/PaymentTerms/1']]),
            $this->order('#gift', [['id' => 'g', 'kind' => 'SALE', 'status' => 'SUCCESS', 'gateway' => 'gift_card']], $fulfilled),
        ]);

        $this->assertSame([], $result['rows']);
        $this->assertSame(['manual_payment' => 1, 'payment_terms' => 1, 'gift_card' => 1], $result['excluded']);
    }

    public function test_a_gift_card_does_not_hide_an_expiring_card_authorization(): void
    {
        $result = $this->analyze([$this->order('#1', [
            ['id' => 'g', 'kind' => 'SALE', 'status' => 'SUCCESS', 'gateway' => 'gift_card'],
            $this->authorization('a', expires: '2026-10-29T00:00:00Z'),
        ])]);

        $this->assertSame(['expiring'], array_column($result['rows'], 'state'));
    }

    public function test_currencies_are_totalled_separately_and_cancelled_orders_are_ignored(): void
    {
        $result = $this->analyze([
            $this->order('#1', [$this->authorization('a', '10.10')]),
            $this->order('#2', [$this->authorization('b', '0.20')]),
            $this->order('#3', [$this->authorization('c', '5.00', currency: 'EUR')], ['totalCapturableSet' => $this->money('5.00', 'EUR')]),
            $this->order('#4', [$this->authorization('d')], ['cancelledAt' => '2026-10-27T00:00:00Z']),
        ]);

        $this->assertSame(['EUR' => ['expiring' => '5.00'], 'USD' => ['expiring' => '10.30']], $result['totals']);
    }

    public function test_a_full_transaction_page_is_unverified_even_with_an_expired_authorization(): void
    {
        $result = $this->analyze([$this->order('#1', array_fill(0, 50, $this->authorization('a', expires: '2026-10-01T00:00:00Z')))]);

        $this->assertSame([['unverified', 'transactions_truncated', null]], array_map(fn (array $row): array => [$row['state'], $row['reason'], $row['amount']], $result['rows']));
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return array{rows: list<array<string, mixed>>, covered: int, excluded: array<string, int>, totals: array<string, array<string, string>>}
     */
    private function analyze(array $orders): array
    {
        return (new AuthorizationExposureAnalyzer)->analyze($orders, CarbonImmutable::parse('2026-10-28T12:00:00Z'), 3);
    }

    /**
     * @param  list<array<string, mixed>>  $transactions
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function order(string $name, array $transactions, array $overrides = []): array
    {
        return [
            'legacyResourceId' => ltrim($name, '#'), 'name' => $name, 'createdAt' => '2026-10-20T00:00:00Z', 'cancelledAt' => null,
            'displayFinancialStatus' => 'AUTHORIZED', 'displayFulfillmentStatus' => 'UNFULFILLED', 'paymentTerms' => null,
            'totalCapturableSet' => $this->money('0.20'), 'totalOutstandingSet' => $this->money('100.00'),
            'transactions' => $transactions, ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function authorization(string $id, string $amount = '100.00', ?string $expires = '2026-10-30T00:00:00Z', string $processed = '2026-10-20T00:00:00Z', string $gateway = 'shopify_payments', string $currency = 'USD'): array
    {
        return ['id' => $id, 'kind' => 'AUTHORIZATION', 'status' => 'SUCCESS', 'gateway' => $gateway, 'manualPaymentGateway' => false, 'multiCapturable' => true, 'authorizationExpiresAt' => $expires, 'processedAt' => $processed, 'parentTransaction' => null, 'amountSet' => $this->money($amount, $currency), 'totalUnsettledSet' => null];
    }

    /** @return array<string, mixed> */
    private function capture(string $parent, string $amount, string $status = 'SUCCESS'): array
    {
        return ['id' => 'c'.$parent.$amount, 'kind' => 'CAPTURE', 'status' => $status, 'gateway' => 'shopify_payments', 'parentTransaction' => ['id' => $parent], 'amountSet' => $this->money($amount)];
    }

    /** @return array{presentmentMoney: array{amount: string, currencyCode: string}} */
    private function money(string $amount, string $currency = 'USD'): array
    {
        return ['presentmentMoney' => ['amount' => $amount, 'currencyCode' => $currency]];
    }
}
