<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesAdministration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class EmailRulesRequest extends FormRequest
{
    use AuthorizesAdministration;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['rules' => ['required', 'array'], 'rules.*' => ['required', 'array'], 'rules.*.mode' => ['required', 'in:off,immediate,digest'], 'rules.*.threshold' => ['required', 'integer', 'min:0', 'max:100000'], 'rules.*.include_zero' => ['required', 'boolean'], 'rules.*.email' => ['required_unless:rules.*.mode,off', 'nullable', 'email:rfc', 'max:254'], 'default_alert_email' => ['nullable', 'email:rfc', 'max:254']];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_keys((array) $this->input('rules')) as $tool) {
                if (! is_string($tool) || ! preg_match('/^[a-z0-9_-]{1,80}$/', $tool)) {
                    $validator->errors()->add('rules', __('Invalid notification rule.'));

                    return;
                }
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        $rules = $this->input('rules');
        if (is_array($rules)) {
            foreach ($rules as $tool => $rule) {
                if (is_array($rule)) {
                    $email = $rule['email'] ?? '';
                    $rules[$tool] = [...$rule, 'include_zero' => filter_var($rule['include_zero'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE), 'email' => is_string($email) ? trim($email) : $email];
                }
            }
        }
        $defaultEmail = $this->input('default_alert_email');
        $this->merge(['rules' => $rules, 'default_alert_email' => is_string($defaultEmail) ? (trim($defaultEmail) ?: null) : $defaultEmail]);
    }
}
