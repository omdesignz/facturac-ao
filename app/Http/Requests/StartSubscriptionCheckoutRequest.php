<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartSubscriptionCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');

        return $workspace instanceof Workspace
            && ! $this->session()->has((string) config('impersonation.session.impersonator'))
            && $this->user()?->can('update', $workspace) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $phone = ['required', 'string', 'regex:/\A9\d{8}\z/'];
        if ($this->routeIs('billing.documents', 'billing.establishments')) {
            $common = [
                'workspace_public_id' => ['required', 'string', Rule::in([$this->attributes->get('currentWorkspace')->public_id])],
                'customer_phone' => $phone,
                'plan_public_id' => ['prohibited'],
                'coupon_code' => ['prohibited'],
                'amount_minor' => ['prohibited'],
                'quantity' => ['prohibited'],
                'establishment_count' => ['prohibited'],
                'reviewed_amount_minor' => ['prohibited'],
                'price_revision' => ['prohibited'],
            ];
            if ($this->routeIs('billing.establishments')) {
                return [
                    ...$common,
                    'establishment_public_id' => ['required', 'string', 'ulid'],
                    'establishment_revision' => ['required', 'string', 'regex:/\A\d{10}\.[a-f0-9]{64}\z/'],
                    'pack_public_id' => ['prohibited'],
                    'pack_revision' => ['prohibited'],
                ];
            }

            return [
                ...$common,
                'pack_public_id' => ['required', 'string', 'ulid'],
                'pack_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'establishment_public_id' => ['prohibited'],
                'establishment_revision' => ['prohibited'],
            ];
        }

        return [
            'workspace_public_id' => [
                Rule::requiredIf($this->header('X-Billing-Confirmation') === 'inline' || $this->has('price_revision')),
                'string',
                Rule::in([$this->attributes->get('currentWorkspace')->public_id]),
            ],
            'plan_public_id' => [
                'required',
                'string',
                Rule::exists('subscription_plans', 'public_id')
                    ->where('is_active', true),
            ],
            'customer_phone' => $phone,
            'coupon_code' => ['nullable', 'string', 'max:32', 'regex:'.PreviewSubscriptionCouponRequest::CODE_PATTERN],
            'price_revision' => ['required_with:reviewed_amount_minor', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'reviewed_amount_minor' => ['required_with:price_revision', 'integer', 'min:0'],
            'establishment_public_id' => ['prohibited'],
            'establishment_revision' => ['prohibited'],
            'establishment_count' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'workspace_public_id.in' => 'A empresa activa mudou. Actualize a página antes de comprar.',
            'pack_public_id.required' => 'Escolha o pacote de documentos que pretende comprar.',
            'pack_revision.required' => 'Actualize a página para confirmar a oferta disponível.',
            'establishment_revision.*' => 'Actualize a página para confirmar o valor proporcional.',
            'establishment_public_id.*' => 'Escolha o estabelecimento que pretende activar.',
            'customer_phone.required' => 'Indique o telemóvel para o pagamento.',
            'customer_phone.regex' => 'Use nove dígitos, começando por 9, sem o indicativo +244.',
            'coupon_code.regex' => 'Este código não existe ou já não está disponível.',
            'coupon_code.max' => 'Este código não existe ou já não está disponível.',
        ];
    }
}
