<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MonthEndRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'month' => ['sometimes', 'required', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:'.now('Africa/Luanda')->format('Y-m')],
            'proofs' => ['sometimes', 'boolean'],
            'saft' => ['sometimes', 'boolean'],
            'fingerprint' => ['sometimes', 'string', 'size:64'],
        ];
    }
}
