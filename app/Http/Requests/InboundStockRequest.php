<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesAdministration;
use Illuminate\Foundation\Http\FormRequest;

class InboundStockRequest extends FormRequest
{
    use AuthorizesAdministration;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'sku' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'expected_on' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
