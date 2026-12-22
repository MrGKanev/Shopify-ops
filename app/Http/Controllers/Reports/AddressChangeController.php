<?php

namespace App\Http\Controllers\Reports;

use App\Application\Exports\CsvExporter;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunAddressChangeReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AddressChangeController extends ReportController
{
    public function create(): View
    {
        return view('reports.address-changes', [...$this->dateRangeViewData(), 'result' => null, 'configurationError' => false, 'reportFailed' => false]);
    }

    public function store(DateRangeReportRequest $request, RunAddressChangeReport $report, QueuedReportRunner $reports): View|RedirectResponse
    {
        $store = $this->resolveStore($request);
        [$start, $end] = $this->dateRange($request);
        $configurationError = $store->missingShopifyCredentials();

        return $this->runQueued($reports, $request, $store, $configurationError, 'address_changes', $report::class, [$start, $end], $start, $end, fn (?ReportResult $result, bool $reportFailed) => view('reports.address-changes', ['startDate' => $start, 'endDate' => $end, 'result' => $result instanceof ReportResult ? $result : null, 'configurationError' => $configurationError, 'reportFailed' => $reportFailed]));
    }

    public function export(DateRangeReportRequest $request, RunAddressChangeReport $report, CsvExporter $csv, QueuedReportRunner $reports): StreamedResponse|RedirectResponse
    {
        $store = $this->resolveStore($request);
        if ($store->missingShopifyCredentials()) {
            return back()->withErrors(['export' => __('reports.shopify_credentials_incomplete')]);
        }
        [$start, $end] = $this->dateRange($request);
        $result = $this->exportResult($reports, $store, 'address_changes', $report::class, [$start, $end], fn () => $report->handle($store, $start, $end), 'Address change CSV export failed.');
        if ($result instanceof RedirectResponse) {
            return $result;
        }
        $rows = array_map(fn (array $row): array => [$row['order_number'], $row['created_at'], $row['changed_at'], $row['gap_mins'], $row['email'], $row['addr_name'], $row['addr_line'], number_format((float) $row['total'], 2, '.', ''), $row['financial'], $row['fulfillment']], $result->rows);

        return $csv->download("address-changes-{$start}-to-{$end}.csv", ['Order', 'Placed', 'Changed', 'Time gap (minutes)', 'Email', 'Address name', 'Current shipping address', 'Total', 'Financial status', 'Fulfillment status'], $rows);
    }
}
