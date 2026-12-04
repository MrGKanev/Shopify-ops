<?php

namespace App\Domain\Reports;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Turns Shopify order transactions into a payment-authorization worklist.
 *
 * Expiry comes only from the transaction's authorizationExpiresAt; it is never derived from the order date.
 * Amounts are in the customer's (presentment) currency. Anything that cannot be established is "unverified".
 */
class AuthorizationExposureAnalyzer
{
    /** Row states, most urgent first. */
    public const STATES = ['expired', 'shipped_uncaptured', 'expiring', 'uncovered', 'unverified'];

    /** Transactions list size requested by AuthorizationExposureOrders.graphql. */
    private const TRANSACTION_LIMIT = 50;

    private const IN_FLIGHT = ['PENDING', 'AWAITING_RESPONSE', 'UNKNOWN'];

    public function __construct(private readonly ExactDecimalAmount $decimal = new ExactDecimalAmount) {}

    /**
     * @param  list<array<string, mixed>>  $orders  Raw AuthorizationExposureOrders nodes.
     * @return array{rows: list<array<string, mixed>>, covered: int, excluded: array<string, int>, totals: array<string, array<string, string>>}
     */
    public function analyze(array $orders, CarbonImmutable $now, int $warningDays, bool $termsAvailable = true): array
    {
        $rows = [];
        $covered = 0;
        $excluded = [];
        foreach ($orders as $order) {
            if (($order['cancelledAt'] ?? null) !== null) {
                continue;
            }
            $result = $this->order($order, $now, $now->addDays($warningDays), $termsAvailable);
            if ($result['excluded'] !== null) {
                $excluded[$result['excluded']] = ($excluded[$result['excluded']] ?? 0) + 1;
            } elseif ($result['rows'] === []) {
                $covered++;
            }
            array_push($rows, ...$result['rows']);
        }
        usort($rows, fn (array $a, array $b): int => [array_search($a['state'], self::STATES, true), $a['expires_at'] === null, strtotime((string) $a['expires_at'])] <=> [array_search($b['state'], self::STATES, true), $b['expires_at'] === null, strtotime((string) $b['expires_at'])]);

        $sums = [];
        foreach ($rows as $row) {
            if ($row['amount'] !== null) {
                $sums[$row['currency']][$row['state']] = ($sums[$row['currency']][$row['state']] ?? BigDecimal::zero())->plus($row['amount']);
            }
        }
        ksort($sums);

        return ['rows' => $rows, 'covered' => $covered, 'excluded' => $excluded, 'totals' => array_map(fn (array $states): array => array_map('strval', $states), $sums)];
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array{rows: list<array<string, mixed>>, excluded: string|null}
     */
    private function order(array $order, CarbonImmutable $now, CarbonImmutable $horizon, bool $termsAvailable): array
    {
        $transactions = array_values(array_filter(is_array($order['transactions'] ?? null) ? $order['transactions'] : [], is_array(...)));
        $financial = (string) ($order['displayFinancialStatus'] ?? '');
        $fulfillment = (string) ($order['displayFulfillmentStatus'] ?? '');
        $hasTerms = ($order['paymentTerms'] ?? null) !== null;

        // Manual methods (COD, bank transfer) and gift cards carry no gateway authorization to expire.
        $exempt = fn (array $t): bool => ($t['manualPaymentGateway'] ?? false) === true || ($t['gateway'] ?? null) === 'gift_card';
        $gatewayTransactions = array_values(array_filter($transactions, fn (array $t): bool => ! $exempt($t)));
        $of = fn (array $kinds, array $statuses): array => array_values(array_filter($gatewayTransactions, fn (array $t): bool => in_array($t['kind'] ?? null, $kinds, true) && in_array($t['status'] ?? null, $statuses, true)));

        $authorizationKinds = ['AUTHORIZATION', 'EMV_AUTHORIZATION'];
        $authorizations = $of($authorizationKinds, ['SUCCESS']);
        $captures = $of(['CAPTURE'], ['SUCCESS']);
        $collected = $captures !== [] || $of(['SALE'], ['SUCCESS']) !== [];

        $notes = [];
        foreach ([['CAPTURE', self::IN_FLIGHT, 'capture_pending'], ['CAPTURE', ['FAILURE', 'ERROR'], 'capture_failed']] as [$kind, $statuses, $note]) {
            if ($of([$kind], $statuses) !== []) {
                $notes[] = $note;
            }
        }
        if ($hasTerms) {
            $notes[] = 'payment_terms';
        } elseif (! $termsAvailable) {
            $notes[] = 'payment_terms_unknown';
        }

        $outstanding = $this->money($order['totalOutstandingSet'] ?? null);
        $row = function (string $state, ?array $money, ?array $authorization, ?string $reason = null) use ($order, $financial, $fulfillment, &$notes, $collected): array {
            $gateway = $authorization['gateway'] ?? null;

            return [
                'state' => $state,
                'order_id' => (string) ($order['legacyResourceId'] ?? ''),
                'order_number' => (string) ($order['name'] ?? ''),
                'created_at' => (string) ($order['createdAt'] ?? ''),
                'financial' => $financial,
                'fulfillment' => $fulfillment,
                'transaction_id' => (string) ($authorization['id'] ?? ''),
                'gateway' => is_string($gateway) ? $gateway : '',
                'amount' => $money === null ? null : (string) $money['amount'],
                'currency' => $money['currency'] ?? '',
                'expires_at' => is_string($authorization['authorizationExpiresAt'] ?? null) ? $authorization['authorizationExpiresAt'] : null,
                'reason' => $reason,
                'notes' => $collected ? $notes : [...$notes, 'no_successful_capture'],
            ];
        };

        if (count($transactions) >= self::TRANSACTION_LIMIT) {
            return ['rows' => [$row('unverified', null, null, 'transactions_truncated')], 'excluded' => null];
        }

        $shippedWithoutCapture = $fulfillment === 'FULFILLED' && ! $collected && ! $hasTerms;
        $live = $this->liveAuthorizations($authorizations, $gatewayTransactions, $captures, $this->money($order['totalCapturableSet'] ?? null));
        $rows = [];
        foreach ($live as [$authorization, $remaining]) {
            $expiry = $this->date($authorization['authorizationExpiresAt'] ?? null);
            if ($remaining === null) {
                $rows[] = $row('unverified', null, $authorization, 'unknown_amount');
            } elseif ($shippedWithoutCapture) {
                $rows[] = $row('shipped_uncaptured', $remaining, $authorization, $expiry !== null && $expiry <= $now ? 'authorization_expired' : null);
            } elseif ($expiry === null) {
                $rows[] = $row('unverified', $remaining, $authorization, 'no_expiry');
            } elseif ($expiry <= $now) {
                $rows[] = $row('expired', $remaining, $authorization);
            } elseif ($expiry <= $horizon) {
                $rows[] = $row('expiring', $remaining, $authorization);
            }
        }
        if ($of($authorizationKinds, self::IN_FLIGHT) !== []) {
            $rows[] = $row('unverified', $outstanding, null, 'authorization_pending');
        }
        if ($live !== [] || $rows !== []) {
            return ['rows' => $rows, 'excluded' => null];
        }

        // No authorization with anything left to capture.
        if ($outstanding !== null && ! $outstanding['amount']->isPositive()) {
            return ['rows' => [], 'excluded' => null];
        }
        if ($hasTerms) {
            return ['rows' => [], 'excluded' => 'payment_terms'];
        }
        if ($authorizations === [] && $gatewayTransactions === []) {
            $exemptTransactions = array_filter($transactions, $exempt);
            if ($exemptTransactions !== []) {
                $manual = array_filter($exemptTransactions, fn (array $t): bool => ($t['manualPaymentGateway'] ?? false) === true);

                return ['rows' => [], 'excluded' => $manual !== [] ? 'manual_payment' : 'gift_card'];
            }
        }
        if ($shippedWithoutCapture && ($gatewayTransactions !== [] || in_array($financial, ['AUTHORIZED', 'EXPIRED'], true))) {
            return ['rows' => [$row('shipped_uncaptured', $outstanding, $authorizations[0] ?? null, 'no_capturable_authorization')], 'excluded' => null];
        }
        if ($authorizations !== []) {
            return ['rows' => [$row('uncovered', $outstanding, null, 'no_capturable_authorization')], 'excluded' => null];
        }
        if (in_array($financial, ['AUTHORIZED', 'EXPIRED'], true)) {
            return ['rows' => [$row('unverified', $outstanding, null, 'no_authorization_data')], 'excluded' => null];
        }

        return ['rows' => [], 'excluded' => 'no_authorization'];
    }

    /**
     * Successful, not voided authorizations that still matter, each with its uncaptured amount (null when unknown).
     *
     * A renewal supersedes the older expiry: an authorization is dropped when a later one names it as parent, or when
     * newer authorizations of the same gateway already cover the order's capturable total.
     *
     * @param  list<array<string, mixed>>  $authorizations
     * @param  list<array<string, mixed>>  $transactions
     * @param  list<array<string, mixed>>  $captures
     * @param  array{amount: BigDecimal, currency: string}|null  $capturable
     * @return list<array{array<string, mixed>, array{amount: BigDecimal, currency: string}|null}>
     */
    private function liveAuthorizations(array $authorizations, array $transactions, array $captures, ?array $capturable): array
    {
        $replaced = [];
        foreach ($transactions as $transaction) {
            $parent = $transaction['parentTransaction']['id'] ?? null;
            if (is_string($parent) && ($transaction['status'] ?? null) === 'SUCCESS' && in_array($transaction['kind'] ?? null, ['VOID', 'AUTHORIZATION', 'EMV_AUTHORIZATION'], true)) {
                $replaced[$parent] = true;
            }
        }
        $time = fn (array $t): int => $this->date($t['processedAt'] ?? $t['createdAt'] ?? null)?->getTimestamp() ?? 0;
        usort($authorizations, fn (array $a, array $b): int => $time($b) <=> $time($a));

        $live = [];
        $covered = [];
        foreach ($authorizations as $authorization) {
            if (isset($replaced[$authorization['id'] ?? ''])) {
                continue;
            }
            $gateway = (string) ($authorization['gateway'] ?? '');
            $remaining = $this->remaining($authorization, $captures, count($authorizations));
            $coverageKey = $gateway.'|'.($remaining['currency'] ?? '');
            if ($capturable !== null && $remaining !== null && $remaining['currency'] === $capturable['currency']
                && isset($covered[$coverageKey]) && ! $capturable['amount']->isGreaterThan($covered[$coverageKey])) {
                continue;
            }
            if ($remaining !== null) {
                $covered[$coverageKey] = ($covered[$coverageKey] ?? BigDecimal::zero())->plus($remaining['amount']);
            }
            if ($remaining === null || $remaining['amount']->isPositive()) {
                $live[] = [$authorization, $remaining];
            }
        }

        return $live;
    }

    /**
     * Shopify's unsettled amount when present (it still includes pending captures); otherwise the authorized
     * amount less the successful captures recorded against this authorization.
     *
     * @param  array<string, mixed>  $authorization
     * @param  list<array<string, mixed>>  $captures
     * @return array{amount: BigDecimal, currency: string}|null
     */
    private function remaining(array $authorization, array $captures, int $authorizationCount): ?array
    {
        $unsettled = $this->money($authorization['totalUnsettledSet'] ?? null);
        $authorized = $this->money($authorization['amountSet'] ?? null);
        $captured = BigDecimal::zero();
        $partlyCaptured = false;
        foreach ($captures as $capture) {
            $parent = $capture['parentTransaction']['id'] ?? null;
            if ($parent === null && $authorizationCount > 1 && $unsettled === null) {
                return null;
            }
            if ($parent !== null && $parent !== ($authorization['id'] ?? null)) {
                continue;
            }
            $amount = $this->money($capture['amountSet'] ?? null);
            if ($amount === null || ($authorized !== null && $amount['currency'] !== $authorized['currency'])) {
                return $unsettled;
            }
            $captured = $captured->plus($amount['amount']);
            $partlyCaptured = true;
        }
        // A single-capture authorization releases whatever the first capture did not take.
        if ($partlyCaptured && ($authorization['multiCapturable'] ?? null) === false && $authorized !== null) {
            return ['amount' => BigDecimal::zero(), 'currency' => $authorized['currency']];
        }
        if ($unsettled !== null || $authorized === null) {
            return $unsettled;
        }
        $left = $authorized['amount']->minus($captured);

        return ['amount' => $left->isNegative() ? BigDecimal::zero() : $left, 'currency' => $authorized['currency']];
    }

    /** @return array{amount: BigDecimal, currency: string}|null */
    private function money(mixed $bag): ?array
    {
        $money = is_array($bag) ? ($bag['presentmentMoney'] ?? null) : null;
        $currency = is_array($money) ? ($money['currencyCode'] ?? null) : null;
        $amount = is_array($money) ? $this->decimal->parse($money['amount'] ?? null) : null;

        return is_string($currency) && $amount !== null ? ['amount' => $amount, 'currency' => $currency] : null;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
