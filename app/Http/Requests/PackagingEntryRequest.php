<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesRunAudits;
use App\Models\PackagingEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PackagingEntryRequest extends FormRequest
{
    use AuthorizesRunAudits;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $type = $this->input('type');
        $minimum = match ($type) {
            PackagingEntry::ADJUSTMENT => -1_000_000,
            PackagingEntry::OPENING, PackagingEntry::COUNT => 0,
            default => 1,
        };

        return [
            'type' => ['required', Rule::in(PackagingEntry::RECORDABLE)],
            'location' => ['required', 'string', 'max:80'],
            'quantity' => ['required', 'integer', 'min:'.$minimum, 'max:1000000', ...($type === PackagingEntry::ADJUSTMENT ? ['not_in:0'] : [])],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'required_if:type,'.PackagingEntry::ADJUSTMENT, 'string', 'max:255'],
            'confirmed' => ['accepted'],
            'submission_key' => ['required', 'uuid'],
        ];
    }
}
