<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LinkSupplyItemRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'catalogue' => ['required', 'ulid'],
            'confirmed' => ['accepted'],
        ];
    }
}
