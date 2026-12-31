<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRepresentativesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');

        return $workspace instanceof Workspace && $this->user()?->can('manageRepresentatives', $workspace) === true;
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'mode' => ['required', Rule::in(['company', 'selected'])],
            'members' => ['present', 'array', 'list', $this->input('mode') === 'company' ? 'max:0' : 'min:1'],
            'members.*' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/', 'distinct:strict'],
            'version' => ['required', 'integer', 'min:0'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'members.min' => 'Escolha pelo menos um representante.',
            'members.max' => 'Para usar a equipa da empresa, limpe a selecção individual.',
            'members.*.distinct' => 'Escolha cada pessoa apenas uma vez.',
        ];
    }
}
