<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\InboxDocument;
use App\Fiscal\Agt\TaxpayerLookup;
use App\Fiscal\StrictCommandJson;
use App\FiscalDocumentType;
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
        $usePasskey = $this->has('passkey_id');
        if ($usePasskey) {
            $binary = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]+\z/'];
            $rules['passkey_id'] = [...$binary, 'max:1366'];
            if ($approval) {
                $rules += [
                    'assertion' => ['required', 'array:clientDataJSON,authenticatorData,signature,userHandle'],
                    'assertion.clientDataJSON' => [...$binary, 'max:3072'],
                    'assertion.authenticatorData' => [...$binary, 'max:2048'],
                    'assertion.signature' => [...$binary, 'max:1400'],
                    'assertion.userHandle' => ['present', 'nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_-]+\z/'],
                ];
            }
        } elseif (! $approval) {
            $rules['password'] = [Rule::requiredIf(time() - (int) $this->session()->get('auth.password_confirmed_at', 0) >= 600), 'nullable', 'string', 'current_password:web'];
        }
        $id = ['required', 'string', 'ulid'];
        $rules += match ($purpose) {
            'detail' => [
                'issuer' => ['required', 'string', 'regex:'.TaxpayerLookup::FORMAT, Rule::notIn(['0000000000', '9999999999'])],
                'number' => ['required', 'string', 'max:60', 'regex:'.InboxDocument::NUMBER],
                'listing_token' => ['sometimes', 'required', 'string', 'max:1800'],
            ],
            'inbox' => [
                'direction' => ['required', Rule::in(['BOTH', 'EMITIDAS', 'RECEBIDAS'])],
                'start' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
                'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start', 'before_or_equal:'.now('Africa/Luanda')->toDateString()],
                'page' => ['required', 'integer', 'min:0', 'max:'.($this->input('direction') === 'BOTH' ? 0 : 9999)],
            ],
            'issue' => $this->has('checkout') ? ['checkout' => $id, 'series' => $id]
                : ['draft' => $id, 'series' => $id, 'revision' => ['required', 'integer', 'min:1']],
            'series' => ['establishment' => ['sometimes', ...$id], 'document_type' => ['sometimes', 'string', Rule::in(array_column(FiscalDocumentType::issuable(), 'value'))], 'year' => ['required', 'integer', 'between:2000,2100'], 'migration' => ['sometimes', 'integer', 'in:1']],
            'simulation' => ['series' => $id, ...($this->has('draft') || $this->has('revision') ? ['draft' => $id, 'revision' => ['required', 'integer', 'min:1']] : [])],
            'status' => ['submission' => $id],
            default => abort(404),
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
        $fields = array_filter(array_keys($rules), static fn (string $field): bool => ! str_contains($field, '.'));
        abort_if(array_diff(array_keys($body), $fields) !== [], 422);

        return $rules;
    }

    protected function passedValidation(): void
    {
        if ($this->filled('password')) {
            $this->session()->put('auth.password_confirmed_at', time());
        }
    }
}
