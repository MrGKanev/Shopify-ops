<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunShippedUnfulfilledReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class ShippedUnfulfilledController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunShippedUnfulfilledReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.shipped-unfulfilled';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function exportsOperationalFields(): bool
    {
        return true;
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Date', 'Customer', 'Email', 'ShipStation status', 'Shopify fulfillment', 'Shopify financial', 'Total'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['order_date'], $row['customer'], $row['email'], 'shipped', $row['sh_fulfillment'], $row['sh_financial'], $row['total']];
    }
}
