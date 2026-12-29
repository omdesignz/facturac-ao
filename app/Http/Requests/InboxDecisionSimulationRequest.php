<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\InboxDocument;
use Illuminate\Validation\Rule;

class InboxDecisionSimulationRequest extends InboxReviewRequest
{
    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    protected function commandRules(array $input): array
    {
        if ($this->routeIs('agt.simulation.finish')) {
            abort_unless(($input['confirmed'] ?? null) === true, 422);

            return ['confirmed' => ['required', 'accepted'], 'token' => ['required', 'string', 'max:8192']];
        }
        $example = ($input['source'] ?? null) === 'example';
        $rules = [
            'source' => ['required', 'string', Rule::in(['example', 'listing'])],
            'action' => ['required', 'string', Rule::in(['C', 'R'])],
        ];
        if (! $example) {
            $rules += [
                'listing_token' => ['required', 'string', 'max:8192'],
                'number' => ['required', 'string', 'max:60', 'regex:'.InboxDocument::NUMBER],
                'issuer' => ['required', 'string', 'max:15'],
            ];
        }
        if (($input['action'] ?? null) === 'R') {
            return $rules + ['reason' => ['required', 'string', Rule::in(['unknown', 'incorrect', 'duplicate', 'other'])]];
        }
        $rules['vat'] = ['required', 'string', Rule::in($example ? ['AD', 'ND', 'LD'] : ['AD', 'ND'])];
        if ($example && ($input['vat'] ?? null) === 'LD') {
            $rules += [
                'lines' => ['required', 'array', 'list', 'size:2'],
                'lines.*' => ['required', 'array:line,choice'],
                'lines.*.line' => ['required', 'integer:strict', 'between:1,2', 'distinct:strict'],
                'lines.*.choice' => ['required', 'string', Rule::in(['exclude', 'deduct', 'pro-rata'])],
            ];
        }

        return $rules;
    }
}
