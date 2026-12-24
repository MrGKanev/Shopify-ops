<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\ReportResult;
use App\Application\Reports\RunNoTrackingReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\NoTrackingRequest;
use Illuminate\Foundation\Http\FormRequest;

class NoTrackingController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunNoTrackingReport::class;

    protected string $request = NoTrackingRequest::class;

    protected string $view = 'reports.no-tracking';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'threshold' => $request === null ? 24 : (int) $request->validated('threshold')];
    }

    protected function exportsOperationalFields(): bool
    {
        return true;
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Placed', 'Fulfillment date', 'Hours since', 'Carrier', 'Status', 'Email', 'Total'];
    }

    protected function csvRow(array $row): array
    {
        $missing = $row['missing_fulfillment'];

        return [$row['order_number'], $row['created_at'], $missing['created_at'], $missing['hours_ago'], $missing['company'], $missing['status'], $row['email'], $row['total']];
    }

    /**
     * One CSV row per fulfillment without tracking.
     *
     * @param  ReportResult<array<string, mixed>>  $result
     * @return list<list<mixed>>
     */
    protected function csvRows(ReportResult $result): array
    {
        $rows = [];
        foreach ($result->rows as $row) {
            foreach ($row['missing'] as $missing) {
                $rows[] = $this->csvRow([...$row, 'missing_fulfillment' => $missing]);
            }
        }

        return $rows;
    }

    protected function csvFilenamePrefix(): string
    {
        return 'fulfilled-without-tracking';
    }
}
