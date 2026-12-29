<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SupplyOptionsRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'search' => ['nullable', 'string', 'max:90'],
            'supply' => ['nullable', 'ulid'],
        ];
    }
}
