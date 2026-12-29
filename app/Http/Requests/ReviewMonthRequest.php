<?php

namespace App\Http\Requests;

use App\Analytics\MonthEndReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewMonthRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'month' => ['required', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:'.now('Africa/Luanda')->format('Y-m')],
            'fingerprint' => ['required', 'string', 'size:64'],
            'revision' => ['required', 'integer', 'min:0'],
            'checks' => ['present', 'array', 'list', 'max:8'],
            'checks.*' => ['required', 'string', 'distinct:strict', Rule::in(MonthEndReport::MANUAL)],
            'complete' => ['required', 'boolean'],
        ];
    }
}
