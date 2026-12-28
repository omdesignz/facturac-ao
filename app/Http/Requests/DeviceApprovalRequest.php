<?php

namespace App\Http\Requests;

use App\Fiscal\StrictCommandJson;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeviceApprovalRequest extends FormRequest
{
    private LegalEntity $company;

    public function authorize(): bool
    {
        $actor = $this->user();
        $workspace = $this->attributes->get('currentWorkspace');
        $company = $workspace instanceof Workspace ? $workspace->legalEntities()->oldest('id')->first() : null;
        if (! $actor instanceof User || ! $company instanceof LegalEntity || ! $actor->hasEnabledTwoFactorAuthentication()
            || ! $actor->can('manageAgtConnection', $company) || $actor->current_workspace_id !== $company->workspace_id
            || $this->session()->has((string) config('impersonation.session.impersonator'))
            || ! $this->isJson() || ! $this->expectsJson() || $this->query->count() || strlen($this->getContent()) > 8192
            || (! $this->isSecure() && ! app()->environment('testing'))) {
            return false;
        }
        $this->company = $company;

        return true;
    }

    public function company(): LegalEntity
    {
        return $this->company;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $approval = $this->routeIs('agt.device.approve');
        $rules = ['company' => ['required', 'string', Rule::in([$this->company->public_id])]];
        $purpose = $this->route('purpose');
        if (! $approval) {
            $rules['password'] = [Rule::requiredIf(time() - (int) $this->session()->get('auth.password_confirmed_at', 0) >= 600), 'nullable', 'string', 'current_password:web'];
        }
        $id = ['required', 'string', 'ulid'];
        $rules += match ($purpose) {
            'issue' => ['draft' => $id, 'series' => $id, 'revision' => ['required', 'integer', 'min:1']],
            'series' => ['year' => ['required', 'integer', 'between:2000,2100']],
            'simulation' => ['series' => $id],
            'status' => ['submission' => $id],
        };
        if ($approval) {
            $signature = ['required', 'string', 'max:1400', 'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/'];
            $rules += ['confirmed' => ['accepted'], 'nonce' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'], 'proof' => $signature];
            if ($purpose !== 'simulation') {
                $rules['signature'] = $signature;
            }
            if ($purpose === 'series') {
                $rules['listing_signature'] = $signature;
            }
        }
        $body = StrictCommandJson::object($this->getContent());
        abort_if(array_diff(array_keys($body), array_keys($rules)) !== [], 422);

        return $rules;
    }

    protected function passedValidation(): void
    {
        if ($this->filled('password')) {
            $this->session()->put('auth.password_confirmed_at', time());
        }
    }
}
