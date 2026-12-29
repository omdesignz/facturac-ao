<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\StrictCommandJson;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InboxHistoryRequest extends FormRequest
{
    private LegalEntity $company;

    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');
        $user = $this->user();
        if (! $workspace instanceof Workspace || ! $user instanceof User || ! $this->isJson() || ! $this->expectsJson()
            || ($this->query->count() > 0) || strlen($this->getContent()) > 32768 || (! $this->isSecure() && ! app()->environment('testing'))) {
            return false;
        }
        $this->company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        DeviceChallenge::authorizeAccount($user, $this->company);

        return true;
    }

    public function company(): LegalEntity
    {
        return $this->company;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = ['company' => ['required', 'string', Rule::in([$this->company->public_id])]];
        $rules += $this->routeIs('agt.history.store') ? [
            'token' => ['required', 'string', 'max:30000'], 'confirmed' => ['required', 'accepted'],
        ] : [
            'direction' => ['required', Rule::in(['BOTH', 'EMITIDAS', 'RECEBIDAS'])],
            'search' => ['nullable', 'string', 'max:64'],
            'page' => ['required', 'integer', 'between:1,50000'],
            'issuer' => ['required_with:number', 'string', 'max:15'],
            'number' => ['required_with:issuer', 'string', 'max:64'],
            'month' => ['nullable', 'date_format:Y-m'],
        ];
        abort_if(array_diff(array_keys(StrictCommandJson::object($this->getContent())), array_keys($rules)) !== [], 422);

        return $rules;
    }
}
