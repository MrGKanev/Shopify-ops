<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesRunAudits;
use Illuminate\Foundation\Http\FormRequest;

class IssueCommentRequest extends FormRequest
{
    use AuthorizesRunAudits;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:4000'],
            'mentions' => ['nullable', 'array', 'max:20'],
            'mentions.*' => ['integer', 'distinct'],
        ];
    }
}
