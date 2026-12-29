<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PortalQuoteRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'response' => ['required', 'string', 'in:accepted,rejected'],
            'version' => ['required', 'string', 'size:64'],
            'request_id' => ['required', 'uuid'],
            'confirmed' => ['accepted'],
        ];
    }
}
