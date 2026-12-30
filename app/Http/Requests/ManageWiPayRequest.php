<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManageWiPayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-wipay') === true && $this->isSecure()
            && app()->isProduction() && $this->isJson() && $this->expectsJson() && ! $this->query->count();
    }

    /** @return array{revision:int,action:string,confirmed:bool,client_id?:string,client_secret?:string} */
    public function change(): array
    {
        $change = [
            'revision' => $this->integer('revision'),
            'action' => $this->string('action')->toString(),
            'confirmed' => $this->boolean('confirmed'),
        ];
        if ($change['action'] === 'stage') {
            $change['client_id'] = $this->string('client_id')->toString();
            $change['client_secret'] = $this->string('client_secret')->toString();
        }

        return $change;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['stage', 'activate', 'discard', 'pause', 'resume'])],
            'client_id' => ['bail', 'prohibited_unless:action,stage', 'required_if:action,stage', 'nullable', 'string', 'max:255', 'regex:/\Awp_[\x21-\x7e]+\z/'],
            'client_secret' => ['bail', 'prohibited_unless:action,stage', 'required_if:action,stage', 'nullable', 'string', 'max:512', 'regex:/\AWPS_[\x21-\x7e]+\z/'],
            'confirmed' => $this->input('action') === 'stage' ? ['prohibited'] : ['accepted'],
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
