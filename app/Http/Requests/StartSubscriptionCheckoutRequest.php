<?php

namespace App\Http\Requests;

use App\Billing\WiPay\WiPayConfiguration;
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
            && $this->user()?->can('update', $workspace) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(WiPayConfiguration $configuration): array
    {
        $phone = ['required', 'string', 'regex:/\A9\d{8}\z/'];
        if (app()->environment('staging')) {
            $phone[] = Rule::in(array_column($configuration->sandboxScenarios(), 'phone'));
        }

        if ($this->routeIs('billing.documents')) {
            return [
                'workspace_public_id' => ['required', 'string', Rule::in([$this->attributes->get('currentWorkspace')->public_id])],
                'pack_public_id' => ['required', 'string', 'ulid'],
                'pack_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'customer_phone' => $phone,
                'plan_public_id' => ['prohibited'],
                'coupon_code' => ['prohibited'],
                'amount_minor' => ['prohibited'],
                'quantity' => ['prohibited'],
            ];
        }

        return [
            'plan_public_id' => [
                'required',
                'string',
                Rule::exists('subscription_plans', 'public_id')
                    ->where('is_active', true),
            ],
            'customer_phone' => $phone,
            'coupon_code' => ['nullable', 'string', 'max:32', 'regex:'.PreviewSubscriptionCouponRequest::CODE_PATTERN],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'workspace_public_id.in' => 'A empresa activa mudou. Actualize a página antes de comprar.',
            'pack_public_id.required' => 'Escolha o pacote de documentos que pretende comprar.',
            'pack_revision.required' => 'Actualize a página para confirmar a oferta disponível.',
            'customer_phone.required' => 'Indique o telemóvel para o pagamento.',
            'customer_phone.regex' => 'Use nove dígitos, começando por 9, sem o indicativo +244.',
            'customer_phone.in' => 'Escolha um dos números de teste da WiPay.',
            'coupon_code.regex' => 'Este código não existe ou já não está disponível.',
            'coupon_code.max' => 'Este código não existe ou já não está disponível.',
        ];
    }
}
