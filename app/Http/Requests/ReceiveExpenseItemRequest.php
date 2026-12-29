<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReceiveExpenseItemRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'confirmed' => ['accepted'],
            'catalogue' => ['required', 'ulid'],
            'establishment' => ['required', 'ulid'],
            'quantity' => ['missing'], 'net_minor' => ['missing'], 'unit_cost' => ['missing'],
        ];
    }
}
