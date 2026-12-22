<?php

namespace App\Http\Requests;

final class SaveMobilePricesRequest extends StorePriceListItemRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'expected_version' => ['required', 'string', 'size:64'],
            'prices.*.catalogue_item' => ['required', 'ulid', 'distinct'],
            'prices.*.unit_price' => ['present', 'nullable', 'numeric', 'min:0', 'max:1000000000', 'regex:/\A(?:0|[1-9]\d*)(?:\.\d{1,2})?\z/'],
            'prices.*.note' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
