<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

final class StoreMobileImportRequest extends StoreDataImportRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'client_key' => ['required', 'uuid'],
            'file_sha256' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }
}
