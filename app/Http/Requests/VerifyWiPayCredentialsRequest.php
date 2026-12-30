<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyWiPayCredentialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-wipay') === true && $this->isSecure()
            && app()->isProduction() && $this->isJson() && $this->expectsJson() && ! $this->query->count();
    }

    /** @return array{client_id:string,client_secret:string} */
    public function credentials(): array
    {
        return [
            'client_id' => $this->string('client_id')->toString(),
            'client_secret' => $this->string('client_secret')->toString(),
        ];
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        if ($this->routeIs('support.wipay.verify-sandbox')) {
            abort_if(array_diff(array_keys($this->all()), ['revision']) !== [], 422, 'O teste da sandbox não aceita credenciais nem outras opções.');

            return ['revision' => ['bail', 'required', 'integer:strict', 'min:1']];
        }

        return [
            ...$this->credentialRules(),
            'action' => ['missing'],
            'revision' => ['missing'],
            'confirmed' => ['missing'],
        ];
    }

    /** @return array<string, list<string>> */
    protected function credentialRules(): array
    {
        return [
            'client_id' => ['bail', 'required', 'string', 'max:255', 'regex:/\Awp_[\x21-\x7e]+\z/'],
            'client_secret' => ['bail', 'required', 'string', 'max:512', 'regex:/\AWPS_[\x21-\x7e]+\z/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'client_id.*' => 'Indique o Client ID de produção que começa por wp_, sem espaços.',
            'client_secret.*' => 'Indique o Client Secret de produção que começa por WPS_, sem espaços.',
            'confirmed.*' => 'Confirme a operação antes de continuar.',
            'action.*' => 'A operação indicada não está disponível.',
            'revision.*' => 'Actualize a página antes de continuar.',
        ];
    }
}
