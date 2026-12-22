<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ConfirmsIssuer;
use Illuminate\Foundation\Http\FormRequest;

final class ConfirmMobileActionRequest extends FormRequest
{
    use ConfirmsIssuer;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->issuerRules(),
            'password' => ['required_without:passkey', 'prohibits:passkey', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['password.required_without' => 'Confirme a sua identidade com a palavra-passe ou uma chave de acesso.'];
    }
}
