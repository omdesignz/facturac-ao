<?php

namespace App\Http\Requests;

use App\ExpenseCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExpenseRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'category' => ['required', 'string', Rule::enum(ExpenseCategory::class)],
            'note' => ['present', 'nullable', 'string', 'max:1000'],
            'revision' => ['required', 'integer', 'min:1'],
        ];
    }
}
