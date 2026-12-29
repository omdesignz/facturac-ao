<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EnterPortalRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'portal_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'portal_code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ];
    }
}
