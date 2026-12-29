<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePayableRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'due_on' => ['present', 'nullable', 'date_format:Y-m-d', 'before_or_equal:2100-12-31'],
            'reminder_days' => ['present', 'nullable', 'integer', 'in:0,1,3,7'],
        ];
    }
}
