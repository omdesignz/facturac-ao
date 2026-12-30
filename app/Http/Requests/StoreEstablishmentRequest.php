<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\SeriesOffices;
use App\Models\Establishment;
use App\Models\Workspace;
use App\Province;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreEstablishmentRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $establishment = $this->route('establishment');

        return [
            'agt_number' => [
                'sometimes', 'nullable', 'string', 'regex:'.SeriesOffices::NUMBER, 'not_regex:/\ASEDE\z/i',
                Rule::unique('establishments', 'agt_number')
                    ->where('legal_entity_id', $this->legalEntityId())
                    ->ignore($establishment instanceof Establishment ? $establishment->id : null),
            ],
            /*
             * The code goes on every document issued from here and cannot mean
             * two places at once within a company, so it is unique and fixed in
             * shape rather than free text.
             */
            'code' => [
                'required',
                'string',
                'regex:/\A[A-Z0-9][A-Z0-9_-]{1,31}\z/',
                Rule::unique('establishments', 'code')
                    ->where('legal_entity_id', $this->legalEntityId())
                    ->ignore($establishment instanceof Establishment ? $establishment->id : null),
            ],
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'address_line' => ['required', 'string', 'max:255'],
            'municipality' => ['nullable', 'string', 'max:255'],
            'province_code' => ['required', new Enum(Province::class)],
            'is_head_office' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'agt_number.unique' => 'Este número de agência já pertence a outro estabelecimento da empresa.',
            'agt_number.regex' => 'Copie o número da agência tal como aparece no Portal do Contribuinte.',
            'agt_number.not_regex' => 'Deixe em branco para uma localização única ou indique o número da agência atribuído pela AGT.',
            'code.unique' => 'Já existe um estabelecimento com este código.',
            'code.regex' => 'O código usa letras maiúsculas, números, hífen ou traço inferior.',
            'province_code.Illuminate\Validation\Rules\Enum' => 'Escolha uma província da lista.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => strtoupper(trim((string) $this->input('code'))),
            'name' => trim((string) $this->input('name')),
            'province_code' => strtoupper(trim((string) $this->input('province_code'))),
            'is_head_office' => $this->boolean('is_head_office'),
            // A place created without saying otherwise is one you can invoice from.
            'is_active' => $this->boolean('is_active', true),
        ]);
    }

    private function legalEntityId(): ?int
    {
        $workspace = $this->attributes->get('currentWorkspace');

        return $workspace instanceof Workspace
            ? $workspace->legalEntities()->oldest('id')->value('id')
            : null;
    }
}
