<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunProductSyncReport;
use App\Http\Requests\ProductSyncRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class ProductSyncController extends StandardReportController
{
    protected string $report = RunProductSyncReport::class;

    protected string $request = ProductSyncRequest::class;

    protected string $view = 'reports.product-sync';

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$request->validated()];
    }
}
