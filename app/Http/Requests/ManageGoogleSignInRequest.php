<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManageGoogleSignInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-google-sign-in') === true && $this->isSecure()
            && app()->isProduction() && $this->isJson() && $this->expectsJson() && ! $this->query->count();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $stage = $this->input('action') === 'stage';

        return [
            'revision' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', Rule::in(['stage', 'activate', 'discard', 'pause', 'resume'])],
            'client_id' => $stage ? ['bail', 'required', 'string', 'max:255', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\.apps\.googleusercontent\.com\z/'] : ['missing'],
            'client_secret' => $stage ? ['bail', 'required', 'string', 'max:512', 'regex:/\A[!-~]+\z/'] : ['missing'],
            'confirmed' => $stage ? ['missing'] : ['required', 'boolean:strict', 'accepted'],
            'redirect' => ['missing'],
            'redirect_uri' => ['missing'],
            'callback' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'client_id.*' => 'Use o ID do cliente Web que termina em .apps.googleusercontent.com.',
            'client_secret.*' => 'Copie o segredo do cliente Web sem espaços nem quebras de linha.',
            'confirmed.*' => 'Confirme a operação para continuar.',
            'revision.*' => 'Actualize a página antes de continuar.',
            'action.*' => 'Escolha uma operação disponível.',
        ];
    }

    /** @return array{revision:int,action:string,credentials:array{client_id:string,client_secret:string}|null} */
    public function change(): array
    {
        $action = $this->string('action')->toString();

        return [
            'revision' => $this->integer('revision'),
            'action' => $action,
            'credentials' => $action === 'stage' ? [
                'client_id' => $this->string('client_id')->toString(),
                'client_secret' => $this->string('client_secret')->toString(),
            ] : null,
        ];
    }
}
