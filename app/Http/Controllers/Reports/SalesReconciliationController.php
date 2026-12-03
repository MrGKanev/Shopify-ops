<?php

namespace App\Http\Controllers\Reports;

use App\Application\Exports\CsvExporter;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunSalesReconciliationReport;
use App\Http\Controllers\Concerns\LogsReportFailure;
use App\Http\Requests\SalesReconciliationRequest;
use Illuminate\Http\RedirectResponse;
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

        return $this->runQueued($reports, $request, $store, $configurationError, 'sales_reconciliation', $report::class, [(string) $request->validated('order_number')], null, null, fn (?ReportResult $result, bool $reportFailed) => view('reports.sales-reconciliation', ['result' => $result, 'reportFailed' => $reportFailed, 'configurationError' => $configurationError]));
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
