<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InviteAdministratorRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');

        return $workspace instanceof Workspace && $this->user()?->can('manageAdministrators', $workspace) === true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'workspace' => ['required', 'string', Rule::in([$this->attributes->get('currentWorkspace')->public_id])],
            'email' => ['required', 'string', 'email', 'max:255'],
            'confirm_admin' => ['accepted'],
            'role' => ['missing'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'workspace.in' => 'A empresa mudou. Recarregue a página antes de convidar alguém.',
            'confirm_admin.accepted' => 'Confirme que quer dar acesso de administração a toda a empresa.',
        ];
    }
}
