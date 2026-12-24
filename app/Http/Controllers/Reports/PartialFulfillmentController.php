<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunPartialFulfillmentReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeDaysThresholdRequest;
use Illuminate\Foundation\Http\FormRequest;

class PartialFulfillmentController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunPartialFulfillmentReport::class;

    protected string $request = DateRangeDaysThresholdRequest::class;

    protected string $view = 'reports.partial-fulfillment';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request, 90), 'threshold' => $request === null ? 7 : (int) $request->validated('threshold')];
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Placed', 'Last fulfillment', 'Days stalled', 'Unfulfilled items', 'Email', 'Total', 'Financial status'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['created_at'], $row['last_fulfilled'], $row['days_stalled'], implode('; ', array_map(fn (array $item): string => $item['name'].($item['sku'] ? ' ['.$item['sku'].']' : '').' ×'.$item['qty'], $row['unfulfilled_items'])), $row['email'], $row['total_price'], $row['financial']];
    }

    protected function csvFilenamePrefix(): string
    {
        return 'partial-fulfillment-stalls';
    }
}
