<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ManageWiPayRequest extends VerifyWiPayCredentialsRequest
{
    /** @return array{revision:int,action:string,confirmed:bool,client_id?:string,client_secret?:string} */
    public function change(): array
    {
        $change = [
            'revision' => $this->integer('revision'),
            'action' => $this->string('action')->toString(),
            'confirmed' => $this->boolean('confirmed'),
        ];

        return $change['action'] === 'stage' ? [...$change, ...$this->credentials()] : $change;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $stage = $this->input('action') === 'stage';

        return [
            'revision' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['stage', 'activate', 'discard', 'pause', 'resume'])],
            ...($stage ? $this->credentialRules() : ['client_id' => ['missing'], 'client_secret' => ['missing']]),
            'confirmed' => $stage ? ['prohibited'] : ['accepted'],
        ];
    }
}
