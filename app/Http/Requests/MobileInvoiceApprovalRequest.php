<?php

namespace App\Http\Requests;

use App\Models\FiscalDocument;

final class MobileInvoiceApprovalRequest extends PreviewMobileInvoiceRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', FiscalDocument::class) === true;
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'client_key' => ['required', 'uuid'],
            'establishment_public_id' => ['required', 'string', 'ulid'],
            'series_public_id' => ['required', 'string', 'ulid'],
            'expected_total_minor' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'password' => ['prohibited'], 'passkey' => ['prohibited'], 'issue' => ['prohibited'], 'signature' => ['prohibited'],
        ];
    }
}
