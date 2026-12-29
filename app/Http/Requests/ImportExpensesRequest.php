<?php

namespace App\Http\Requests;

use App\ExpenseCategory;
use App\Fiscal\StrictCommandJson;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportExpensesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->isJson() && $this->expectsJson() && ! $this->query->count() && strlen($this->getContent()) <= 65536
            && ($this->isSecure() || app()->environment('testing', 'local'));
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        $body = StrictCommandJson::object($this->getContent(), 6);
        abort_if(array_diff(array_keys($body), ['items', 'confirmed']) !== [], 422);

        return [
            'confirmed' => ['required', 'accepted'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'items.*' => ['required', 'array:token,category,lines'],
            'items.*.token' => ['required', 'string', 'distinct:strict', 'max:6000'],
            'items.*.lines' => ['sometimes', 'required', 'string', 'distinct:strict', 'max:48000'],
            'items.*.category' => ['required', 'string', Rule::enum(ExpenseCategory::class)],
        ];
    }
}
