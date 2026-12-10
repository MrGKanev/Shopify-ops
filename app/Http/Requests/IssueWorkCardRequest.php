<?php

namespace App\Http\Requests;

class IssueWorkCardRequest extends UpdateOperationalIssueRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'waiting_reason' => ['nullable', 'string', 'max:500'],
            'reminder_at' => ['nullable', 'date', 'after:now'],
            'checklist' => ['nullable', 'array', 'max:30'],
            'checklist.*' => ['array:text,done,remove'],
            'checklist.*.text' => ['required', 'string', 'max:200'],
            'checklist.*.remove' => ['sometimes', 'boolean'],
            'checklist.*.done' => ['required', 'boolean'],
            'new_task' => ['nullable', 'string', 'max:200'],
        ];
    }
}
