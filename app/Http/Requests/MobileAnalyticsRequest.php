<?php

namespace App\Http\Requests;

use App\Analytics\AnalyticsPeriod;
use App\Models\FiscalDocument;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MobileAnalyticsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', FiscalDocument::class) === true;
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'period' => ['sometimes', Rule::in([...array_column(AnalyticsPeriod::options(), 'value'), 'custom'])],
            'from' => ['required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'to' => ['required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function period(): AnalyticsPeriod
    {
        $key = $this->validated('period', 'this_month');
        if ($key !== 'custom') {
            return AnalyticsPeriod::fromKey($key);
        }
        $from = CarbonImmutable::parse($this->validated('from'), 'Africa/Luanda');
        $to = CarbonImmutable::parse($this->validated('to'), 'Africa/Luanda');
        if ($from->diffInDays($to) >= 366) {
            throw ValidationException::withMessages(['to' => 'Escolha até 366 dias para comparar o período anterior.']);
        }

        return AnalyticsPeriod::custom($from, $to);
    }
}
