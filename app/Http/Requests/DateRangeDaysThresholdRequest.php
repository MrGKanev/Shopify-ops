<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesRunAudits;
use App\Http\Requests\Concerns\HasDateRangeRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared request for reports that take a start/end date range and a threshold of 1–365 days.
 */
class DateRangeDaysThresholdRequest extends FormRequest
{
    use AuthorizesRunAudits, HasDateRangeRules;

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return $this->dateRangeRules() + ['threshold' => ['required', 'integer', 'min:1', 'max:365']];
    }
}
