<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunCatalogQualityReport;
use App\Http\Requests\CatalogQualityRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class CatalogQualityController extends StandardReportController
{
    protected string $report = RunCatalogQualityReport::class;

    protected string $request = CatalogQualityRequest::class;

    protected string $view = 'reports.catalog-quality';

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return $request->boolean('include_customs') ? [true, $request->validated('after')] : [];
    }
}
