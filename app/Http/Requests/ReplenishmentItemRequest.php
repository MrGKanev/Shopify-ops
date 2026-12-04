<?php

namespace App\Http\Requests;

use App\Application\Reports\ImportReplenishmentItems;
use App\Http\Requests\Concerns\AuthorizesAdministration;
use Illuminate\Foundation\Http\FormRequest;

class ReplenishmentItemRequest extends FormRequest
{
    use AuthorizesAdministration;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ImportReplenishmentItems::rules() + ['supplier_id' => ['required', 'integer']];
    }
}
