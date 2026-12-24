<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PackagingMaterialRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'unit' => ['required', 'string', 'max:24'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'reorder_target' => ['nullable', 'integer', 'min:1', 'max:1000000', ...($this->filled('low_stock_threshold') ? ['gt:low_stock_threshold'] : [])],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
