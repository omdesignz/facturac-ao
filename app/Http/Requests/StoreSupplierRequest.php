<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\TaxpayerLookup;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');
        if (! $workspace instanceof Workspace) {
            return false;
        }
        $company = $workspace->legalEntities()->oldest('id')->first();

        return $company !== null && $this->user()?->can('createSupplier', $company) === true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nif'))) {
            $this->merge(['nif' => strtoupper((string) preg_replace('/[. -]/', '', $this->input('nif')))]);
        }
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $this->input('name')))]);
        }
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['bail', 'required', 'string', 'ulid'],
            'nif' => ['bail', 'required', 'string', 'regex:'.TaxpayerLookup::FORMAT, Rule::notIn(TaxpayerLookup::PLACEHOLDERS)],
            'name' => ['bail', 'required', 'string', 'min:2', 'max:255', 'regex:/[\p{L}\p{N}]/u', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'nif.required' => 'Indique o NIF ou BI do fornecedor.',
            'nif.regex' => 'Use dez algarismos ou o BI com nove algarismos, duas letras e três algarismos.',
            'nif.not_in' => 'Indique o NIF ou BI do fornecedor. Não use um número genérico.',
            'name.required' => 'Indique o nome do fornecedor.',
            'name.min' => 'Indique pelo menos dois caracteres.',
            'name.max' => 'Use até 255 caracteres.',
            'name.regex' => 'Indique o nome do fornecedor.',
            'name.not_regex' => 'Retire os caracteres invisíveis do nome.',
        ];
    }
}
