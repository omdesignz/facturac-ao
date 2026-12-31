<?php

namespace App\Http\Requests;

use App\Fiscal\Pos\PosMoney;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class ReconcileWiPayPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-wipay') === true && $this->isSecure()
            && app()->isProduction() && config('billing.wipay.manual_reconciliation_enabled')
            && $this->isJson() && $this->expectsJson() && ! $this->query->count();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'reference' => ['bail', 'required', 'string', 'ulid'],
            'transaction_id' => ['bail', 'required', 'string', 'uuid', 'not_in:00000000-0000-0000-0000-000000000000'],
            'order' => ['bail', 'required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'amount' => ['bail', 'required', 'string', 'max:12', 'regex:'.PosMoney::PATTERN],
            'processed_at' => ['bail', 'required', 'string', 'date_format:Y-m-d\TH:i'],
            'confirmed' => ['accepted'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['amount' => PosMoney::normalise($this->input('amount'))]);
    }

    /** @return array{reference:string,transaction_id:string,order:string,amount_minor:int,processed_at:CarbonImmutable,confirmed:bool} */
    public function evidence(): array
    {
        return [
            'reference' => strtolower($this->validated('reference')),
            'transaction_id' => strtolower($this->validated('transaction_id')),
            'order' => $this->validated('order'),
            'amount_minor' => PosMoney::toMinor($this->validated('amount')),
            'processed_at' => CarbonImmutable::parse($this->validated('processed_at'), 'Africa/Luanda'),
            'confirmed' => $this->boolean('confirmed'),
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'reference.*' => 'Copie o campo «A sua referência» dos detalhes da transacção WiPay.',
            'transaction_id.*' => 'Indique o ID da transacção indicado pela WiPay.',
            'order.*' => 'Introduza os algarismos do número de ordem no é-Kwanza, sem zeros à esquerda.',
            'amount.*' => 'Indique o valor bruto em kwanzas, com até duas casas decimais.',
            'processed_at.*' => 'Indique a data e a hora do pagamento no é-Kwanza.',
            'confirmed.*' => 'Confirme que verificou o crédito na conta do comerciante.',
        ];
    }
}
