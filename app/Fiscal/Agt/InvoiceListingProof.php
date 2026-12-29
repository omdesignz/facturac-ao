<?php

namespace App\Fiscal\Agt;

use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use JsonException;

final class InvoiceListingProof
{
    /** A short-lived receipt from an approved period lookup. Nothing is stored.
     * @param  array<string,mixed>  $row
     */
    public function issue(LegalEntity $company, User $actor, array $row): string
    {
        $number = str_starts_with($row['number'], $row['type'].' ') ? $row['number'] : $row['type'].' '.$row['number'];

        return Crypt::encryptString(json_encode([
            'scope' => $this->scope($company, $actor), 'expires' => now()->getTimestamp() + 1200,
            'issuer' => $row['supplier'], 'number' => $number,
            'facts' => ['documentNo' => $row['number'], ...Arr::only($row, ['date', 'currency', 'net', 'tax', 'gross', 'status', 'acceptance', 'validation'])],
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function verify(LegalEntity $company, User $actor, #[\SensitiveParameter] array $request): array
    {
        $token = $request['listing_token'];
        try {
            $data = base64_encode(base64_decode($token, true) ?: '') === $token
                ? json_decode(Crypt::decryptString($token), true, 6, JSON_THROW_ON_ERROR) : null;
        } catch (DecryptException|JsonException) {
            $data = null;
        }
        if (($data['scope'] ?? null) !== $this->scope($company, $actor)
            || $data['expires'] <= now()->getTimestamp() || $data['issuer'] !== $request['issuer'] || $data['number'] !== $request['number']) {
            throw ValidationException::withMessages(['approval' => 'A consulta anterior expirou ou mudou. Volte a consultar em Por período.']);
        }

        $raw = $data['facts']['documentNo'] ?? $request['number'];
        if (! in_array($raw, [$request['number'], substr($request['number'], 3)], true)) {
            throw ValidationException::withMessages(['approval' => 'A referência da factura mudou. Volte a consultar em Por período.']);
        }

        return $data['facts'];
    }

    /** @return array<string,mixed> */
    private function scope(LegalEntity $company, User $actor): array
    {
        return ['purpose' => 'agt-inbox-detail-source-v1', 'workspace' => $company->workspace_id, 'company' => $company->public_id,
            'nif' => $company->tax_identification_number, 'actor' => $actor->id, 'session' => hash('sha256', session()->getId())];
    }
}
