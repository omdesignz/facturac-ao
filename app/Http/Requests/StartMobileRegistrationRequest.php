<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;

class StartMobileRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Features::enabled(Features::registration()) && Features::enabled(Features::emailVerification());
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');
        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['email' => ['bail', 'required', 'string', 'max:255', 'email']];
    }
}
