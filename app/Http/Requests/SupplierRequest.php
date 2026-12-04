<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesAdministration;
use Illuminate\Foundation\Http\FormRequest;

class SupplierRequest extends FormRequest
{
    use AuthorizesAdministration;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'lead_time_days' => ['required', 'integer', 'min:0', 'max:730'],
            'safety_days' => ['required', 'integer', 'min:0', 'max:730'],
            'cover_days' => ['required', 'integer', 'min:0', 'max:730'],
        ];
    }
}
