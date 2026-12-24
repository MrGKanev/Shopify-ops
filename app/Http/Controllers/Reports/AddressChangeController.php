<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunAddressChangeReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class AddressChangeController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunAddressChangeReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.address-changes';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Placed', 'Changed', 'Time gap (minutes)', 'Email', 'Address name', 'Current shipping address', 'Total', 'Financial status', 'Fulfillment status'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['created_at'], $row['changed_at'], $row['gap_mins'], $row['email'], $row['addr_name'], $row['addr_line'], number_format((float) $row['total'], 2, '.', ''), $row['financial'], $row['fulfillment']];
    }
}
