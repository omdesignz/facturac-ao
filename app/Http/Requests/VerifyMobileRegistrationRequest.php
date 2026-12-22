<?php

namespace App\Http\Requests;

class VerifyMobileRegistrationRequest extends StartMobileRegistrationRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'challenge' => ['required', 'string', 'size:64', 'alpha_num:ascii'],
            'code' => ['required', 'string', 'regex:/^[0-9]{8}$/D'],
        ];
    }
}
