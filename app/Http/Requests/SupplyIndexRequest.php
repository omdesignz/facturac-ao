<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SupplyIndexRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:90'],
            'supplier' => ['nullable', 'ulid'],
            'place' => ['nullable', 'ulid'],
            'filter' => ['nullable', 'string', 'in:all,product,service,low'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
