<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DecideMovementRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'classification' => ['required', 'string', 'in:document,payment,expense,fee,transfer,other,reopen'],
            'target' => ['required_if:classification,document,payment,expense', 'nullable', 'ulid'],
            'note' => ['required_if:classification,other', 'nullable', 'string', 'max:240'],
            'confirmed' => ['accepted'],
        ];
    }
}
