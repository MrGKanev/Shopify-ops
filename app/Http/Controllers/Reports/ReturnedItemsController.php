<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunReturnedItemsReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class ReturnedItemsController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunReturnedItemsReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.returned-items';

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
