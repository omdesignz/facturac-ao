<?php

namespace App\Http\Requests;

class StoreMobileRegistrationRequest extends StartMobileRegistrationRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'ticket' => ['required', 'string', 'size:64', 'alpha_num:ascii'],
            'name' => ['required', 'string', 'max:255'],
            'workspace_name' => ['required', 'string', 'min:2', 'max:120'],
            'profile_reminder' => ['sometimes', 'boolean'],
            'password' => ['required', 'string', 'max:255', 'confirmed'],
            'password_confirmation' => ['required', 'string', 'max:255'],
        ];
    }
}
