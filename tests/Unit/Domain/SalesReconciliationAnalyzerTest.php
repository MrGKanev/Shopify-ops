<?php

namespace Tests\Unit\Domain;

use App\Domain\Reports\ExactDecimalAmount;
use App\Domain\Reports\SalesReconciliationAnalyzer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\SalesReconciliationFixtures;

class SalesReconciliationAnalyzerTest extends TestCase
{
    use SalesReconciliationFixtures;

    public function test_refund_only_order_nets_sales_and_cash_to_zero_on_their_own_dates(): void
    {
        $data = $this->collected();
        $data['agreements'][] = $this->agreement('2', '2026-10-10T12:00:00Z', 'REFUND', [$this->sale('2', 'RETURN', '-100.00')]);
        $data['order']['transactions'][] = $this->payment('12', 'REFUND', '100.00', '2026-10-11T22:30:00Z');
        $data['order']['refunds'][] = ['id' => 'gid://shopify/Refund/1', 'createdAt' => '2026-10-11T22:30:00Z', 'return' => null, 'totalRefundedSet' => ['presentmentMoney' => $this->money('100.00')], 'transactions' => ['nodes' => [['id' => 'gid://shopify/OrderTransaction/12']]]];
        $data['balance'][] = $this->ledgerEntry('2', 'REFUND', '12', '-100.00', '0.00', '-100.00', '78', '2026-10-11T22:30:00Z');
        $data['payouts']['78'] = $this->payoutRecord('78', '2026-10-15T00:00:00Z');

        $result = $this->analyze($data);

        $summary = $result['summaries'][0];
        $this->assertSame(['100.00', '-100.00', '0.00', '100.00', '100.00', '0.00'], [$summary['goods_sold'], $summary['goods_reversed'], $summary['sales'], $summary['cash_in'], $summary['cash_out'], $summary['difference']]);
        $this->assertSame([], $result['findings']);
        $this->assertSame('2026-10-10', $this->entry($result, 'sale_reversed')['date']);
        $this->assertSame('2026-10-12', $this->entry($result, 'refund_paid')['date'], 'Dates follow the shop timezone.');
        $this->assertSame([['currency' => 'EUR', 'gross' => '0.00', 'fees' => '3.00', 'net' => '-3.00', 'paid_out' => '-3.00', 'awaiting_payout' => '0']], $result['settlement']);
        $this->assertSame(['2026-10-05', '2026-10-15'], array_column($this->entries($result, 'payout_share'), 'date'));
    }

    public function test_even_exchange_adds_and_reverses_goods_without_new_cash(): void
    {
        $data = $this->collected();
        $data['agreements'][] = $this->agreement('2', '2026-10-08T09:00:00Z', 'RETURN', [$this->sale('2', 'RETURN', '-100.00'), $this->sale('3', 'ORDER', '100.00')]);
        $data['returns'] = [[...$this->returnRecord(), 'exchange_lines' => [['id' => 'gid://shopify/ExchangeLineItem/1', 'quantity' => 1, 'unprocessedQuantity' => 0, 'lineItems' => [['sku' => 'BLUE-M']]]]]];

        $result = $this->analyze($data);

        $summary = $result['summaries'][0];
        $this->assertSame(['200.00', '-100.00', '100.00', '100.00', '0', '0.00'], [$summary['goods_sold'], $summary['goods_reversed'], $summary['sales'], $summary['cash_in'], $summary['cash_out'], $summary['difference']]);
        $this->assertSame([], $result['findings']);
        $this->assertSame('BLUE-M', $this->entry($result, 'exchange_item')['detail']);
        $this->assertNull($this->entry($result, 'physical_disposition')['amount']);
    }

    public function test_store_credit_return_is_non_cash_settlement_not_a_cash_refund(): void
    {
        $data = $this->collected();
        $data['agreements'][] = $this->agreement('2', '2026-10-08T09:00:00Z', 'RETURN', [$this->sale('2', 'RETURN', '-100.00')]);
        $data['order']['transactions'][] = $this->payment('12', 'REFUND', '100.00', '2026-10-09T09:00:00Z', 'shopify_store_credit');
        $data['returns'] = [$this->returnRecord()];

        $result = $this->analyze($data);

        $summary = $result['summaries'][0];
        $this->assertSame(['0.00', '100.00', '0', '100.00', '0.00'], [$summary['sales'], $summary['cash_in'], $summary['cash_out'], $summary['credit_out'], $summary['difference']]);
        $this->assertSame([], $result['findings']);
        $this->assertSame('2026-10-09', $this->entry($result, 'store_credit_issued')['date']);
        $this->assertCount(1, $this->entries($result, 'ledger_gross'));
    }

    public function test_unrefunded_return_and_unpaid_balance_are_findings_not_corrections(): void
    {
        $data = $this->collected();
        $data['agreements'][] = $this->agreement('2', '2026-10-08T09:00:00Z', 'RETURN', [$this->sale('2', 'RETURN', '-40.00')]);

        $this->assertSame(['owed_to_customer'], array_column($this->analyze($data)['findings'], 'code'));

        $data['agreements'][1] = $this->agreement('2', '2026-10-08T09:00:00Z', 'ORDER_EDIT', [$this->sale('2', 'ORDER', '25.00')]);

        $result = $this->analyze($data);

        $this->assertSame('25.00', $result['summaries'][0]['difference']);
        $this->assertSame(['outstanding', 'outstanding_mismatch'], array_column($result['findings'], 'code'));
    }

    public function test_pending_transactions_are_listed_separately_and_not_counted(): void
    {
        $data = $this->collected();
        $data['agreements'][] = $this->agreement('2', '2026-10-08T09:00:00Z', 'RETURN', [$this->sale('2', 'RETURN', '-100.00')]);
        $data['order']['transactions'][] = $this->payment('12', 'REFUND', '100.00', '2026-10-09T09:00:00Z', status: 'PENDING');
        $data['returns'] = [$this->returnRecord('OPEN')];

        $result = $this->analyze($data);

        $this->assertSame('pending', $this->entry($result, 'pending_transaction')['section']);
        $this->assertSame('pending', $this->entry($result, 'return')['section']);
        $this->assertSame('0', $result['summaries'][0]['cash_out']);
        $this->assertContains('pending_transaction', array_column($result['findings'], 'code'));
        $this->assertContains('open_return', array_column($result['findings'], 'code'));
    }

    #[TestWith(['SUGGESTED_REFUND', 'SUCCESS'])]
    #[TestWith(['SALE', 'FUTURE_STATUS'])]
    public function test_unsupported_transactions_block_the_difference(string $kind, string $status): void
    {
        $data = $this->collected();
        $data['order']['transactions'][] = $this->payment('12', $kind, '5.00', '2026-10-09T09:00:00Z', status: $status);

        $result = $this->analyze($data);

        $this->assertNull($result['summaries'][0]['difference']);
        $this->assertSame('unsupported', $this->entry($result, 'unsupported_transaction')['section']);
    }

    #[TestWith(['UNKNOWN', 'PRODUCT', '5.00'])]
    #[TestWith(['ORDER', 'UNKNOWN', '5.00'])]
    #[TestWith(['RETURN', 'PRODUCT', '5.00'])]
    public function test_unsupported_sales_records_are_never_guessed(string $action, string $line, string $amount): void
    {
        $data = $this->collected();
        $data['agreements'][] = $this->agreement('2', '2026-10-08T09:00:00Z', 'UNKNOWN', [$this->sale('2', $action, $amount, $line)]);

        $result = $this->analyze($data);

        $this->assertSame('100.00', $result['summaries'][0]['sales']);
        $this->assertNull($result['summaries'][0]['difference']);
        $this->assertSame('unsupported', $this->entry($result, 'unsupported_sale')['section']);
    }

    public function test_currencies_are_never_combined(): void
    {
        $data = $this->collected();
        $data['order']['transactions'][] = $this->payment('12', 'SALE', '7.00', '2026-10-09T09:00:00Z', 'manual', currency: 'USD');

        $result = $this->analyze($data);

        $this->assertSame(['EUR', 'USD'], array_column($result['summaries'], 'currency'));
        $this->assertSame('0.00', $result['summaries'][0]['difference']);
        $this->assertNull($result['summaries'][1]['difference']);
        $this->assertSame('unmatched', $this->entry($result, 'settlement_unverified')['section']);
    }

    #[TestWith(['sales_complete'])]
    #[TestWith(['transactions_complete'])]
    #[TestWith(['test'])]
    public function test_incomplete_or_test_data_has_no_confirmed_difference(string $case): void
    {
        $data = $this->collected();
        if ($case === 'test') {
            $data['order']['test'] = true;
        } else {
            $data[$case] = false;
        }

        $this->assertNull($this->analyze($data)['summaries'][0]['difference']);
    }

    public function test_ledger_entries_that_do_not_match_are_kept_out_of_settlement_totals(): void
    {
        $data = $this->collected();
        $data['balance'] = [
            $this->ledgerEntry('1', 'CHARGE', '999', '100.00', '3.00', '97.00'),
            $this->ledgerEntry('2', 'ADJUSTMENT', '11', '-1.00', '0.00', '-1.00'),
        ];

        $result = $this->analyze($data);

        $this->assertSame([], $result['settlement']);
        $this->assertSame(['unmatched_ledger_entry', 'unsupported_ledger_entry', 'missing_ledger_entry'], array_column($result['findings'], 'code'));
    }

    public function test_unassigned_payout_is_pending_and_amount_differences_are_reported(): void
    {
        $data = $this->collected();
        $data['balance'] = [$this->ledgerEntry('1', 'CHARGE', '11', '90.00', '3.00', '87.00', null)];
        $data['payouts'] = [];

        $result = $this->analyze($data);

        $this->assertSame('pending', $this->entry($result, 'payout_share')['section']);
        $this->assertSame('87.00', $result['settlement'][0]['awaiting_payout']);
        $this->assertSame(['ledger_amount_mismatch'], array_column($result['findings'], 'code'));
    }

    public function test_paid_payout_in_another_currency_is_not_shown_as_settled(): void
    {
        $data = $this->collected();
        $data['payouts']['77']['net']['currencyCode'] = 'USD';

        $result = $this->analyze($data);

        $this->assertSame('pending', $this->entry($result, 'payout_share')['section']);
        $this->assertSame('0', $result['settlement'][0]['paid_out']);
        $this->assertSame('97.00', $result['settlement'][0]['awaiting_payout']);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed> */
    private function analyze(array $data): array
    {
        return (new SalesReconciliationAnalyzer(new ExactDecimalAmount))->analyze($data);
    }

    /** @param array<string, mixed> $result
     * @return list<array<string, mixed>> */
    private function entries(array $result, string $category): array
    {
        return array_values(array_filter($result['entries'], fn (array $entry): bool => $entry['category'] === $category));
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed> */
    private function entry(array $result, string $category): array
    {
        return $this->entries($result, $category)[0];
    }
}
