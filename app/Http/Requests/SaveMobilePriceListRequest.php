<?php

namespace App\Http\Requests;

final class SaveMobilePriceListRequest extends MobileVersionRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            ...($this->isMethod('post') ? ['client_key' => ['required', 'uuid']] : parent::rules()),
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'description' => ['present', 'nullable', 'string', 'max:255'],
            'is_default' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
