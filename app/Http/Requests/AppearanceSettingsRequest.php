<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesAdministration;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class AppearanceSettingsRequest extends FormRequest
{
    use AuthorizesAdministration;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, ValidationRule|\Illuminate\Contracts\Validation\Rule|string>>
     */
    public function rules(): array
    {
        return [
            'site_name' => ['required', 'string', 'max:80'],
            'logo' => ['nullable', File::image()->max('2mb')->dimensions(Rule::dimensions()->maxWidth(1600)->maxHeight(800)), 'mimes:jpg,jpeg,png,webp'],
            'login_image' => ['nullable', File::image()->max('5mb')->dimensions(Rule::dimensions()->maxWidth(3840)->maxHeight(3840)), 'mimes:jpg,jpeg,png,webp'],
            'remove_logo' => ['nullable', 'boolean'],
            'remove_login_image' => ['nullable', 'boolean'],
            'custom_links' => ['array', 'max:5'],
            'custom_links.*' => ['required', 'array'],
            'custom_links.*.label' => ['required', 'string', 'max:40'],
            'custom_links.*.url' => ['required', 'url:http,https', 'max:2048'],
            'custom_links.*.audience' => ['required', Rule::in(['all', 'operator', 'admin'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'custom_links.*.url.required' => 'Моля, въведете адрес за допълнителния линк.',
            'custom_links.*.url.url' => 'Адресът на допълнителния линк трябва да започва с http:// или https://.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $inputLinks = $this->input('custom_links', []);
        $links = $inputLinks;
        if (is_array($inputLinks)) {
            $links = collect($inputLinks)
                ->map(function (mixed $link): mixed {
                    if (! is_array($link)) {
                        return $link;
                    }
                    $label = $link['label'] ?? '';
                    $url = $link['url'] ?? '';

                    return [
                        'label' => is_string($label) ? trim($label) : $label,
                        'url' => is_string($url) ? trim($url) : $url,
                        'audience' => $link['audience'] ?? 'all',
                    ];
                })
                ->filter(fn (mixed $link): bool => ! is_array($link) || $link['label'] !== '' || $link['url'] !== '')
                ->values()
                ->all();
        }

        $siteName = $this->input('site_name');
        $this->merge([
            'site_name' => is_string($siteName) ? trim($siteName) : $siteName,
            'custom_links' => $links,
        ]);
    }
}
