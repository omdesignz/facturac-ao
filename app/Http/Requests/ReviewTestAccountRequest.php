<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ReviewTestAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSupportStaff() === true
            && ! $this->session()->has((string) config('impersonation.session.impersonator'));
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'expected' => ['required', 'string', 'in:unreviewed,test,regular'],
            'decision' => ['required', 'string', 'in:unreviewed,test,regular'],
        ];
    }
}
