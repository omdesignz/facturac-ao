<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RecordExpensePaymentRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'request_id' => ['required', 'uuid'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Luanda')->toDateString()],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'reference' => ['nullable', 'string', 'max:180'],
            'confirmed' => ['accepted'],
        ];
    }
}
