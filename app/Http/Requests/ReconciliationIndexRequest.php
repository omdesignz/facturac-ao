<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReconciliationIndexRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:'.now('Africa/Luanda')->format('Y-m')],
            'account' => ['nullable', 'string', 'size:64'],
            'status' => ['nullable', 'string', 'in:pending,reviewed,all'],
            'batch' => ['nullable', 'ulid'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
