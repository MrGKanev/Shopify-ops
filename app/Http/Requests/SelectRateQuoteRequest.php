<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SelectRateQuoteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['service_code' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9_-]+\z/'], 'confirmed' => ['required', 'accepted']];
    }
}
