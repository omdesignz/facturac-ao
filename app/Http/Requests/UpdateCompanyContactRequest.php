<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesCompanyPhone;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateCompanyContactRequest extends FormRequest
{
    use ValidatesCompanyPhone;

    private LegalEntity $company;

    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');
        $company = $workspace instanceof Workspace ? $workspace->legalEntities()->oldest('id')->first() : null;
        if (! $company || ! $this->user()?->can('updateContact', $company)) {
            return false;
        }
        $this->company = $company;

        return true;
    }

    public function company(): LegalEntity
    {
        return $this->company;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareCompanyPhone();
    }

    /** @return array<string,array<mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'string', Rule::in([$this->company->public_id])],
            'contact_phone' => ['present', ...$this->companyPhoneRules()],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return $this->companyPhoneMessages();
    }
}
