<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesRunAudits;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared request for reports that take no input beyond the active store.
 */
class ReportRequest extends FormRequest
{
    use AuthorizesRunAudits;

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [];
    }
}
