<?php

namespace App\Http\Requests;

use App\Support\PrivateEvidence;
use Illuminate\Foundation\Http\FormRequest;

class ExpenseAttachmentRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'payment' => ['nullable', 'ulid'],
            'file' => PrivateEvidence::rules(),
        ];
    }
}
