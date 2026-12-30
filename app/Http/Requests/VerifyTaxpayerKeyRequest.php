<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\TaxpayerLookup;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VerifyTaxpayerKeyRequest extends FormRequest
{
    private LegalEntity $company;

    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');
        $entity = $workspace instanceof Workspace ? $workspace->legalEntities()->oldest('id')->first() : null;
        $user = $this->user();
        if (! $entity instanceof LegalEntity || ! TaxpayerLookup::eligible($entity->tax_identification_number)
            || $entity->agtConnections()->where('environment', 'production')->whereNotNull('device_signing')->exists()
            || ! $user instanceof User || ! $user->can('manageAgtConnection', $entity)
            || $this->session()->has((string) config('impersonation.session.impersonator'))
            || (! $this->isSecure() && ! app()->environment('testing', 'local'))) {
            return false;
        }
        $this->company = $entity;

        return $this->isMethod('GET') || ($this->isJson() && $this->expectsJson() && $this->query->count() === 0);
    }

    public function company(): LegalEntity
    {
        return $this->company;
    }

    /** @return array{previous: ?string, check_agt: bool, public_key: ?string, nonce: string, proof: string, agt_signature?: string} */
    public function proofData(): array
    {
        $validated = $this->safe();

        $data = [
            'previous' => $validated->filled('previous') ? $validated->string('previous')->toString() : null,
            'check_agt' => $validated->boolean('check_agt'),
            'public_key' => $validated->filled('public_key') ? $validated->string('public_key')->toString() : null,
            'nonce' => $validated->string('nonce')->toString(),
            'proof' => $validated->string('proof')->toString(),
        ];
        if ($data['check_agt']) {
            $data['agt_signature'] = $validated->string('agt_signature')->toString();
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->isMethod('GET')) {
            return [];
        }

        $rules = [
            'company' => ['required', 'string', Rule::in([$this->company->public_id])],
            'nif' => ['required', 'string', Rule::in([$this->company->tax_identification_number])],
            'previous' => ['present', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'check_agt' => ['required', 'boolean:strict'],
            'confirmed' => ['accepted'],
        ];
        if ($this->routeIs('agt.taxpayer-keys.store')) {
            $signature = ['required', 'string', 'max:1400', 'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/'];
            $rules += [
                'nonce' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
                'public_key' => ['present', $this->company->agt_taxpayer_public_key === null ? 'required' : 'nullable',
                    'string', 'max:2048', 'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/'],
                'proof' => $signature,
                'agt_signature' => $this->input('check_agt') === true ? $signature : ['missing'],
            ];
        }
        abort_if(array_diff(array_keys($this->all()), array_keys($rules)) !== [], 422, 'Pedido de verificação inválido.');

        return $rules;
    }
}
