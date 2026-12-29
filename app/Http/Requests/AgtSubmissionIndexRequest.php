<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AgtSubmissionIndexRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(['all', 'valid', 'active', 'attention'])],
            'submission' => ['nullable', 'string', 'ulid'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
