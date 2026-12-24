<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunNoteFlagReport;
use App\Http\Requests\NoteFlagRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class NoteFlagController extends StandardReportController
{
    protected string $report = RunNoteFlagReport::class;

    protected string $request = NoteFlagRequest::class;

    protected string $view = 'reports.note-flags';

    private const string DEFAULT_KEYWORDS = 'urgent, hold, cancel, wrong, error, stop, do not ship, dont ship, wait, attention';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'keywords' => $request === null ? self::DEFAULT_KEYWORDS : (string) $request->validated('keywords')];
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        $keywords = array_values(array_filter(array_map(fn (string $keyword): string => mb_strtolower(trim($keyword)), explode(',', $values['keywords']))));

        return [$values['startDate'], $values['endDate'], $keywords];
    }
}
