<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ManageCouponAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSupportStaff() === true && ! $this->session()->has((string) config('impersonation.session.impersonator'));
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'in:lookup,assign,revoke'],
            'nif' => ['exclude_if:action,revoke', 'required', 'string', 'regex:/\A[A-Za-z0-9]{9,32}\z/'],
            'company' => ['exclude_if:action,lookup', 'required', 'ulid'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['nif.regex' => 'Confira o NIF da empresa.', 'nif.required' => 'Indique o NIF da empresa.'];
    }
}
