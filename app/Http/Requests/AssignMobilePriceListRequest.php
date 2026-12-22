<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AssignMobilePriceListRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return ['expected_price_list_public_id' => ['present', 'nullable', 'ulid'], 'assigned' => ['required', 'boolean']];
    }
}
