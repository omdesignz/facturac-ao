<?php

namespace App\Http\Requests;

use App\Billing\SubscriptionCouponPricer;
use App\Models\DocumentPack;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreDocumentPackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSupportStaff() === true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'regex:/\A[1-9]\d{0,8}\z/'],
            'amount' => [
                'bail', 'required', 'string', 'max:16', 'regex:/\A(?:0|[1-9]\d*)(?:\.\d{1,2})?\z/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $minor = StoreSubscriptionPackageRequest::minorUnits((string) $value);
                    if ($minor < SubscriptionCouponPricer::MINIMUM_CHARGE_MINOR || $minor > DocumentPack::maximumAmountMinor()) {
                        $maximum = number_format(DocumentPack::maximumAmountMinor() / 100, 2, ',', ' ');
                        $fail("O preço deve estar entre 1 Kz e {$maximum} Kz.");
                    }
                },
            ],
            'is_active' => ['required', 'boolean'],
            'revision' => $this->route('pack') instanceof DocumentPack ? ['required', 'integer', 'min:1'] : ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'quantity.required' => 'Indique o número de documentos.',
            'quantity.regex' => 'Indique um número inteiro entre 1 e 999 999 999.',
            'amount.required' => 'Indique o preço do pacote em kwanzas.',
            'amount.regex' => 'Indique o preço com até duas casas decimais.',
        ];
    }

    /** @return array{quantity: int, amount_minor: int, is_active: bool} */
    public function packData(): array
    {
        return [
            'quantity' => (int) $this->validated('quantity'),
            'amount_minor' => StoreSubscriptionPackageRequest::minorUnits((string) $this->validated('amount')),
            'is_active' => $this->boolean('is_active'),
        ];
    }
}
