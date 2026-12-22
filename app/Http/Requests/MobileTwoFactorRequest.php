<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MobileTwoFactorRequest extends FormRequest
{
    /** @return array<string,array<mixed>> */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'code' => $this->routeIs('mobile.v1.account.two-factor.confirm') ? ['required', 'string', 'regex:/^[0-9]{6}$/D'] : ['prohibited'],
        ];
    }
}
