<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunItemMismatchReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class ItemMismatchController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunItemMismatchReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.item-mismatch';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Date', 'Email', 'Order type', 'Missing', 'Extra', 'Missing required', 'Total'];
    }

    protected function csvRow(array $row): array
    {
        $format = fn (array $items): string => implode('; ', array_map(fn (string $sku, int $qty): string => $sku.' ×'.$qty, array_keys($items), $items));

        return [$row['order_number'], $row['created_at'], $row['email'], $row['order_type'], $format($row['missing']), $format($row['extra']), implode('; ', $row['missing_required']), $row['total']];
    }
}
