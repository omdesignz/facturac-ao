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
            'prices.*.note' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
