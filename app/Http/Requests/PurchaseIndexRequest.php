<?php

namespace App\Http\Requests;

use App\ExpenseCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PurchaseIndexRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'supplier' => ['nullable', 'string', 'ulid'],
            'expense' => ['nullable', 'string', 'ulid'],
            'selection' => ['sometimes', 'bail', 'array', 'list', 'min:1', 'max:10', 'prohibits:supplier,expense'],
            'selection.*' => ['bail', 'required', 'string', 'ulid', 'distinct:ignore_case'],
            'payment' => ['nullable', 'string', Rule::in(['pending', 'open', 'paid'])],
            'due_by' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', 'string', Rule::in(['recent', 'name', 'count'])],
            'category' => ['nullable', 'string', Rule::enum(ExpenseCategory::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
