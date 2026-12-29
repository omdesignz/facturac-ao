<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RemoveExpenseItemRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'confirmed' => ['accepted'],
        ];
    }
}
