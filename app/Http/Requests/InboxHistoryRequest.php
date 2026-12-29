<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class InboxHistoryRequest extends InboxReviewRequest
{
    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    protected function commandRules(array $input): array
    {
        return $this->routeIs('agt.history.store') ? [
            'token' => ['required', 'string', 'max:30000'], 'confirmed' => ['required', 'accepted'],
        ] : [
            'direction' => ['required', Rule::in(['BOTH', 'EMITIDAS', 'RECEBIDAS'])],
            'search' => ['nullable', 'string', 'max:64'],
            'page' => ['required', 'integer', 'between:1,50000'],
            'issuer' => ['required_with:number', 'string', 'max:15'],
            'number' => ['required_with:issuer', 'string', 'max:64'],
            'month' => ['nullable', 'date_format:Y-m'],
        ];
    }
}
