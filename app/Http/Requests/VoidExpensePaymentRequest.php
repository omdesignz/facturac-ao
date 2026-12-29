<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VoidExpensePaymentRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'confirmed' => ['accepted'],
        ];
    }
}
