<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\ReportResult;
use App\Application\Reports\RunAuthorizationExposureReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use Illuminate\Foundation\Http\FormRequest;

class AuthorizationExposureController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunAuthorizationExposureReport::class;

    protected string $view = 'reports.authorization-exposure';

    private const int DEFAULT_DAYS = 3;

    protected function formValues(?FormRequest $request): array
    {
        if ($request === null) {
            return ['days' => self::DEFAULT_DAYS];
        }

        return ['days' => (int) ($request->validate(['days' => ['nullable', 'integer', 'between:1,'.RunAuthorizationExposureReport::MAX_WARNING_DAYS]])['days'] ?? self::DEFAULT_DAYS)];
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Order ID', 'State', 'Reason', 'Amount', 'Currency', 'Authorization expires', 'Gateway', 'Authorization transaction', 'Financial status', 'Fulfillment status', 'Notes', 'Checked at'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['order_id'], $row['state'], $row['reason'], $row['amount'], $row['currency'], $row['expires_at'], $row['gateway'], $row['transaction_id'], $row['financial'], $row['fulfillment'], implode('; ', $row['notes'])];
    }

    /**
     * Each row ends with the time the authorizations were checked.
     *
     * @param  ReportResult<array<string, mixed>>  $result
     * @return list<list<mixed>>
     */
    protected function csvRows(ReportResult $result): array
    {
        return array_map(fn (array $row): array => [...$this->csvRow($row), $result->meta['checkedAt']], $result->rows);
    }
}
