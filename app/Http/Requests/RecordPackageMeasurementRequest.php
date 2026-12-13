<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RecordPackageMeasurementRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'generation' => ['required', 'integer', 'min:1'],
            'submission_id' => ['required', 'uuid'],
            'package_number' => ['required', 'integer', 'min:1', 'max:100'],
            'package_tracking' => ['nullable', 'string', 'max:100'],
            'package_type' => ['nullable', 'string', 'max:80'],
            'weight_g' => ['required', 'integer', 'min:1', 'max:1000000'],
            'length_mm' => ['required', 'integer', 'min:1', 'max:10000'],
            'width_mm' => ['required', 'integer', 'min:1', 'max:10000'],
            'height_mm' => ['required', 'integer', 'min:1', 'max:10000'],
        ];
    }
}
