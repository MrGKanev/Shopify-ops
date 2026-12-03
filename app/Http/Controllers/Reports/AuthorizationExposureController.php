<?php

namespace App\Http\Controllers\Reports;

use App\Application\Exports\CsvExporter;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Application\Reports\RunAuthorizationExposureReport;
use App\Http\Controllers\Concerns\LogsReportFailure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AuthorizationExposureController extends ReportController
{
    use LogsReportFailure;

    private const DEFAULT_DAYS = 3;

    public function create(): View
    {
        return view('reports.authorization-exposure', ['days' => self::DEFAULT_DAYS, 'result' => null, 'reportFailed' => false, 'configurationError' => false]);
    }

    public function store(Request $request, RunAuthorizationExposureReport $report, QueuedReportRunner $reports): View|RedirectResponse
    {
        $days = $this->days($request);
        $store = $this->resolveStore($request);
        $configurationError = $store->missingShopifyCredentials();

        return $this->runQueued($reports, $request, $store, $configurationError, 'authorization_exposure', $report::class, [$days], null, null, fn (?ReportResult $result, bool $reportFailed) => view('reports.authorization-exposure', ['days' => $days, 'result' => $result, 'reportFailed' => $reportFailed, 'configurationError' => $configurationError]));
    }

    public function export(Request $request, RunAuthorizationExposureReport $report, CsvExporter $csv, QueuedReportRunner $reports): StreamedResponse|RedirectResponse
    {
        $days = $this->days($request);
        $store = $this->resolveStore($request);
        if ($store->missingShopifyCredentials()) {
            return back()->withErrors(['export' => __('reports.shopify_credentials_incomplete')]);
        }
        try {
            $result = $reports->completedResult($store, 'authorization_exposure', $report::class, [$days]) ?? $report->handle($store, $days);
        } catch (Throwable $exception) {
            $this->logFailure('Authorization exposure CSV export failed.', $exception, $store);

            return back()->withErrors(['export' => __('reports.export_failed')]);
        }
        $rows = array_map(fn (array $row): array => [$row['order_number'], $row['order_id'], $row['state'], $row['reason'], $row['amount'], $row['currency'], $row['expires_at'], $row['gateway'], $row['transaction_id'], $row['financial'], $row['fulfillment'], implode('; ', $row['notes']), $result->meta['checkedAt']], $result->rows);

        return $csv->download('authorization-exposure-'.now()->toDateString().'.csv', ['Order', 'Order ID', 'State', 'Reason', 'Amount', 'Currency', 'Authorization expires', 'Gateway', 'Authorization transaction', 'Financial status', 'Fulfillment status', 'Notes', 'Checked at'], $rows);
    }

    private function days(Request $request): int
    {
        return (int) ($request->validate(['days' => ['nullable', 'integer', 'between:1,'.RunAuthorizationExposureReport::MAX_WARNING_DAYS]])['days'] ?? self::DEFAULT_DAYS);
    }
}
