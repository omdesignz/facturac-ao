<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PreviewStatementRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'account' => ['required', 'string', 'min:2', 'max:80', 'not_regex:/[\x00-\x1f\x7f]/u'],
            'currency' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'file' => ['bail', 'required', 'file', 'max:4096', 'extensions:csv,xlsx'],
            'preview' => [$this->routeIs('bank.store') ? 'required' : 'prohibited', 'string', 'max:2000'],
            'confirmed' => [$this->routeIs('bank.store') ? 'accepted' : 'prohibited'],
        ];
    }
}
