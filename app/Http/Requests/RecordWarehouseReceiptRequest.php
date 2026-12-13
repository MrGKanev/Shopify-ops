<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RecordWarehouseReceiptRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'reference' => ['required', 'string', 'max:90', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/'],
            'return_gid' => ['required', 'string', 'regex:~\Agid://shopify/Return/[0-9]{1,32}\z~'],
            'fulfillment_line_gid' => ['required', 'string', 'regex:~\Agid://shopify/FulfillmentLineItem/[0-9]{1,32}\z~'],
            'location_gid' => ['required', 'string', 'regex:~\Agid://shopify/Location/[0-9]{1,32}\z~'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],
        ];
    }
}
