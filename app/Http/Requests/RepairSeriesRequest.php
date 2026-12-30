<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RepairSeriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSupportStaff() === true && $this->user()->hasEnabledTwoFactorAuthentication()
            && ! $this->session()->has((string) config('impersonation.session.impersonator'));
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'establishment' => ['required', 'string', 'ulid'],
            'revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }
}
