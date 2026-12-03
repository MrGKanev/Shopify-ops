<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesRunAudits;
use App\Http\Requests\Concerns\HasOrderNumberRules;
use Illuminate\Foundation\Http\FormRequest;

class SalesReconciliationRequest extends FormRequest
{
    use AuthorizesRunAudits;
    use HasOrderNumberRules;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'order_number' => ['required', 'string', 'max:64', $this->orderNumberRule()],
        ];
    }

    protected function prepareForValidation(): void
    {
        $value = $this->input('order_number');

        if (is_string($value)) {
            $this->merge(['order_number' => $this->stripOrderNumberHash($value)]);
        }
    }
}
