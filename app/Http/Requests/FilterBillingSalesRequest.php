<?php

namespace App\Http\Requests;

use App\Billing\DocumentPackSales;
use App\Billing\PlatformRevenue;
use Illuminate\Foundation\Http\FormRequest;

class FilterBillingSalesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSupportStaff() === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'empresa' => ['nullable', 'string', 'max:120'],
            'from' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'to' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from.date_format' => 'Indique uma data inicial válida.',
            'to.date_format' => 'Indique uma data final válida.',
            'to.after_or_equal' => 'A data final não pode ser anterior à data inicial.',
        ];
    }

    public function buyer(): string
    {
        return trim((string) $this->validated('empresa'));
    }

    public function packSales(): DocumentPackSales
    {
        return new DocumentPackSales($this->validated('from'), $this->validated('to'));
    }

    public function platformRevenue(): PlatformRevenue
    {
        return new PlatformRevenue($this->validated('from'), $this->validated('to'));
    }
}
