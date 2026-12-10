<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IssueWorkflowRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-administration') ?? false;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'source_tool' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_]*\z/'],
            'owner_user_id' => ['nullable', 'integer'],
            'due_days' => ['required', 'integer', 'between:0,365'],
            'escalation_hours' => ['required', 'integer', 'between:1,8760'],
            'escalation_user_id' => ['required', 'integer'],
            'enabled' => ['required', 'boolean'],
        ];
    }
}
