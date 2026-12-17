<?php

namespace App\Http\Controllers\Reports;

use App\Application\Exports\CsvExporter;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunSalesReconciliationPeriodReport;
use App\Application\Reports\RunSalesReconciliationReport;
use App\Http\Controllers\Concerns\LogsReportFailure;
use App\Http\Requests\DateRangeReportRequest;
use App\Http\Requests\SalesReconciliationRequest;
use App\Models\ReportRun;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SalesReconciliationController extends ReportController
{
    use LogsReportFailure;

    public function create(): View
    {
        return view('reports.sales-reconciliation', ['result' => null, 'reportFailed' => false, 'configurationError' => false]);
    }

    public function store(SalesReconciliationRequest $request, RunSalesReconciliationReport $report, QueuedReportRunner $reports): View|RedirectResponse
    {
        $store = $this->resolveStore($request);
        $configurationError = $store->missingShopifyCredentials();

        return $this->runQueued($reports, $request, $store, $configurationError, 'sales_reconciliation', $report::class, [(string) $request->validated('order_number')], null, null, function (?ReportResult $result, bool $reportFailed, ?ReportRun $run) use ($store, $configurationError): View {
            $fingerprints = $this->fingerprints($store, $result);
            $reviewed = $fingerprints === [] ? [] : DB::table('sales_reconciliation_reviews')->where('store_id', $store->id)
                ->whereIn('fingerprint', $fingerprints)->pluck('reviewed_at', 'fingerprint')->all();

            return view('reports.sales-reconciliation', compact('result', 'reportFailed', 'configurationError', 'run', 'fingerprints', 'reviewed'));
        });
    }

    public function period(DateRangeReportRequest $request, QueuedReportRunner $reports): View|RedirectResponse
    {
        $start = (string) $request->validated('start_date');
        $end = (string) $request->validated('end_date');
        if (Carbon::parse($start)->diffInDays(Carbon::parse($end)) >= 31) {
            throw ValidationException::withMessages(['end_date' => __('Choose a period of up to 31 days.')]);
        }
        $store = $this->resolveStore($request);
        $configurationError = $store->missingShopifyCredentials();

        return $this->runQueued(
            $reports, $request, $store, $configurationError, 'sales_reconciliation', RunSalesReconciliationPeriodReport::class,
            [$start, $end], $start, $end,
            fn (?ReportResult $period, bool $reportFailed): View => view('reports.sales-reconciliation', [
                'period' => $period, 'result' => null, 'reportFailed' => $reportFailed, 'configurationError' => $configurationError,
            ]),
        );
    }

    public function review(Request $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $input = $request->validate(['report_run' => ['required', 'integer', 'min:1'], 'finding' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        $run = $store->reportRuns()->where('tool', 'sales_reconciliation')->where('report', RunSalesReconciliationReport::class)
            ->where('status', 'completed')->whereKey((int) $input['report_run'])->firstOrFail();
        $result = $run->result();
        abort_unless($result !== null && in_array($input['finding'], $this->fingerprints($store, $result), true), 404);

        DB::table('sales_reconciliation_reviews')->insertOrIgnore([
            'store_id' => $store->id, 'fingerprint' => $input['finding'],
            'user_id' => $this->authenticatedUser($request)->id, 'reviewed_at' => now(),
        ]);

        return redirect()->route('reports.sales-reconciliation.result', [
            'report_run' => $run->id, 'order_number' => $result->params['order_number'],
        ])->with('status', __('Finding marked as reviewed.'));
    }

    /**
     * @param  ReportResult<array<string, mixed>>|null  $result
     * @return array<int, string>
     */
    private function fingerprints(Store $store, ?ReportResult $result): array
    {
        if ($result === null || ! ($result->meta['found'] ?? false) || ($result->meta['shop'] ?? null) !== $store->shopify_store) {
            return [];
        }

        $fingerprints = [];
        foreach ($result->rows as $index => $finding) {
            $reference = $finding['reference'];
            $evidence = [];
            if (in_array($finding['code'], ['outstanding', 'owed_to_customer', 'outstanding_mismatch'], true)) {
                $currency = explode(' ', $reference, 2)[0];
                $evidence = array_values(array_filter($result->meta['summaries'], fn (array $summary): bool => $summary['currency'] === $currency));
            } elseif ($reference !== '') {
                $evidence = array_values(array_filter($result->meta['entries'], fn (array $entry): bool => in_array($reference, [$entry['reference'], $entry['related'], $entry['payout_id']], true)));
            }

            // Findings without linkable evidence cannot be reliably recognized in a future run.
            if ($evidence !== []) {
                $encoded = array_map(fn (array $item): string => json_encode($item, JSON_THROW_ON_ERROR), $evidence);
                sort($encoded, SORT_STRING);
                $fingerprints[$index] = hash('sha256', json_encode([
                    $store->shopify_store, $result->meta['order']['id'], $finding['code'], $reference, $result->truncated, $encoded,
                ], JSON_THROW_ON_ERROR));
            }
        }

        return $fingerprints;
    }

    public function export(SalesReconciliationRequest $request, RunSalesReconciliationReport $report, CsvExporter $csv, QueuedReportRunner $reports): StreamedResponse|RedirectResponse
    {
        $store = $this->resolveStore($request);
        $orderNumber = (string) $request->validated('order_number');
        if ($store->missingShopifyCredentials()) {
            return back()->withErrors(['export' => __('reports.shopify_credentials_incomplete')]);
        }
        try {
            $result = $reports->completedResult($store, 'sales_reconciliation', $report::class, [$orderNumber]) ?? $report->handle($store, $orderNumber);
        } catch (Throwable $exception) {
            $this->logFailure('Sales reconciliation CSV export failed.', $exception, $store);

            return back()->withErrors(['export' => __('reports.export_failed')]);
        }
        if (! $result->meta['found']) {
            return back()->withErrors(['export' => __('No order with this number was found.')]);
        }
        $name = $result->meta['order']['name'];
        $url = "https://{$store->shopify_store}.myshopify.com/admin/orders/{$result->meta['order']['id']}";
        $row = fn (string $section, string $category, ?string $date = null, ?string $currency = null, ?string $amount = null, ?int $quantity = null, string $detail = '', string $reference = '', string $related = ''): array => [$name, $section, $category, $date, $currency, $amount, $quantity, $detail, $reference, $related, $url];
        $rows = [];
        foreach ($result->meta['entries'] as $entry) {
            $rows[] = $row($entry['section'], $entry['category'], $entry['date'], $entry['currency'], $entry['amount'], $entry['quantity'], $entry['detail'], $entry['reference'], $entry['related']);
        }
        foreach ($result->meta['summaries'] as $summary) {
            foreach (['goods_sold', 'goods_reversed', 'sales', 'cash_in', 'cash_out', 'credit_in', 'credit_out', 'difference', 'reported_outstanding'] as $key) {
                $rows[] = $row('summary', $key, currency: $summary['currency'], amount: $summary[$key], detail: $key === 'difference' ? implode(' ', $summary['reasons']) : '');
            }
        }
        foreach ($result->meta['settlement'] as $summary) {
            foreach (['gross', 'fees', 'net', 'paid_out', 'awaiting_payout'] as $key) {
                $rows[] = $row('settlement_summary', $key, currency: $summary['currency'], amount: $summary[$key]);
            }
        }
        foreach ($result->rows as $finding) {
            $rows[] = $row('finding', $finding['code'], detail: $finding['message'], reference: $finding['reference']);
        }
        foreach ($result->meta['notes'] as $note) {
            $rows[] = $row('coverage', 'note', detail: $note);
        }

        return $csv->download("sales-reconciliation-{$orderNumber}.csv", ['Order', 'Section', 'Category', 'Event date', 'Currency', 'Amount', 'Quantity', 'Detail', 'Source ID', 'Related ID', 'Order URL'], $rows);
    }
}
