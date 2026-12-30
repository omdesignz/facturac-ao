<?php

namespace App\Http\Requests;

use App\LegalEntityStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CompanyDirectoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSupportStaff() === true
            && ! $this->session()->has((string) config('impersonation.session.impersonator'));
    }

    /** @return array<string,array<mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['pending', ...array_column(LegalEntityStatus::cases(), 'value')])],
            'review' => ['nullable', 'string', 'in:possible,test,regular,customers'],
            'nif' => ['nullable', 'string', 'in:invalid,generic,pending,attention'],
            'resumo' => ['sometimes', 'boolean', Rule::prohibitedIf($this->routeIs('support.companies.export-excel'))],
        ];
    }

    /** @return array{search:string,status:string,review:string,nif:string} */
    public function filters(): array
    {
        return [
            'search' => trim((string) $this->validated('search')),
            'status' => (string) $this->validated('status'),
            'review' => (string) $this->validated('review'),
            'nif' => (string) $this->validated('nif'),
        ];
    }
}
