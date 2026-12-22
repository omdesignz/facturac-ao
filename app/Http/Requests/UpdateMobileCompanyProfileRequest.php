<?php

namespace App\Http\Requests;

final class UpdateMobileCompanyProfileRequest extends UpdateOnboardingRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'expected_version' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
        ];
    }
}
