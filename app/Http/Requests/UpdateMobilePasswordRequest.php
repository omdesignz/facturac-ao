<?php

namespace App\Http\Requests;

use App\Actions\Fortify\PasswordValidationRules;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMobilePasswordRequest extends FormRequest
{
    use PasswordValidationRules;

    /** @return array<string,array<mixed>> */
    public function rules(): array
    {
        return [
            'new_password' => ['bail', 'max:255', ...$this->passwordRules()],
        ];
    }
}
