<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunGiftCardsReport;
use App\Http\Requests\GiftCardsRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class GiftCardsController extends StandardReportController
{
    protected string $report = RunGiftCardsReport::class;

    protected string $request = GiftCardsRequest::class;

    protected string $view = 'reports.gift-cards';

    protected function formValues(?FormRequest $request): array
    {
        return ['days' => $request === null ? 30 : (int) $request->validated('days')];
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$values['days'], now()->getTimestamp()];
    }
}
