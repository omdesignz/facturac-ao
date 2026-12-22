<?php

namespace App\Http\Requests;

final class OperateMobileAgtRequest extends StoreAgtConnectionCheckRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'expected_version' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],

            'environment' => ['prohibited'],
        ];
    }
}
