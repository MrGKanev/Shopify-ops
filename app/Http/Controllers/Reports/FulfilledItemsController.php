<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunFulfilledItemsReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class FulfilledItemsController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunFulfilledItemsReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.fulfilled-items';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function csvHeaders(): array
    {
        return ['Product', 'Quantity', 'Master SKU', 'Source SKUs'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['product'], $row['quantity'], $row['sku'] ?? '', implode('; ', $row['source_skus'] ?? [])];
    }
}
