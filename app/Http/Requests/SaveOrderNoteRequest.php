<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesRunAudits;
use App\Http\Requests\Concerns\HasOrderNumberRules;
use Illuminate\Foundation\Http\FormRequest;

class SaveOrderNoteRequest extends FormRequest
{
    use AuthorizesRunAudits, HasOrderNumberRules;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'order_id' => ['required', 'digits_between:1,20'],
            'order_number' => ['required', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $orderNumber = $this->input('order_number');
        $note = $this->input('note');
        $this->merge([
            'note' => is_string($note) ? trim($note) : $note,
            'order_number' => is_string($orderNumber) ? $this->stripOrderNumberHash($orderNumber) : $orderNumber,
        ]);
    }
}
