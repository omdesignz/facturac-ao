<?php

namespace App\Http\Requests\Concerns;

trait ValidatesCompanyPhone
{
    /** @return list<string> */
    protected function companyPhoneRules(): array
    {
        return ['nullable', 'string', 'regex:/\A(?:\+244[1-9][0-9]{8}|\+(?!244)[1-9][0-9]{7,14})\z/'];
    }

    /** @return array<string,string> */
    protected function companyPhoneMessages(): array
    {
        return ['contact_phone.regex' => 'Indique os 9 dígitos do telefone em Angola ou um número internacional com o indicativo +.'];
    }

    protected function prepareCompanyPhone(): void
    {
        $raw = $this->input('contact_phone');
        if (! is_string($raw)) {
            return;
        }

        $phone = (string) preg_replace('/[\s().-]+/u', '', $raw);
        if ($phone === '') {
            return;
        }
        $this->merge(['contact_phone' => match (true) {
            preg_match('/\A[0-9]{9}\z/', $phone) === 1 => '+244'.$phone,
            preg_match('/\A244[0-9]{9}\z/', $phone) === 1 => '+'.$phone,
            str_starts_with($phone, '00') => '+'.substr($phone, 2),
            default => $phone,
        }]);
    }
}
