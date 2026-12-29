<?php

namespace App\Http\Requests;

use App\Support\PrivateEvidence;
use Illuminate\Foundation\Http\FormRequest;

class SubmitPortalMessageRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', 'in:proof,correction'],
            'message' => ['required_if:kind,correction', 'nullable', 'string', 'max:1000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u'],
            'request_id' => ['required', 'uuid'],
            'file' => $this->input('kind') === 'proof' ? PrivateEvidence::rules() : ['prohibited'],
            'confirmed' => ['accepted'],
        ];
    }
}
