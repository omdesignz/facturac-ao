<?php

namespace App\Fiscal\Agt;

use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use JsonException;

/** An isolated exercise. There is deliberately no AGT transport, signing input or fiscal write here. */
final readonly class InboxDecisionSimulation
{
    private const int LIFETIME = 180;

    public function __construct(private InvoiceListingProof $listing) {}

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function review(LegalEntity $company, User $actor, #[\SensitiveParameter] array $input): array
    {
        $example = $input['source'] === 'example';
        if ($example) {
            $invoice = [
                'number' => 'Exemplo 01', 'issuer' => 'Fornecedor fictício', 'currency' => 'AOA',
                'net' => 1000000, 'tax' => 140000, 'gross' => 1140000,
            ];
        } else {
            $facts = $this->listing->verify($company, $actor, $input);
            if ($company->tax_identification_number === $input['issuer'] || ($facts['validation'] ?? null) !== 'V'
                || ($facts['status'] ?? null) !== 'N' || ($facts['acceptance'] ?? null) !== 'N'
                || ! isset($facts['net'], $facts['tax'], $facts['gross'], $facts['currency'], $facts['date'])
                || $facts['gross'] <= 0 || $facts['tax'] < 0 || $facts['net'] < 0 || $facts['gross'] !== $facts['net'] + $facts['tax']) {
                throw ValidationException::withMessages(['approval' => 'Apenas uma factura recebida, validada e por confirmar com totais completos permite este exercício.']);
            }
            $invoice = Arr::only($facts, ['currency', 'date', 'net', 'tax', 'gross']) + Arr::only($input, ['number', 'issuer']);
        }

        $review = ['invoice' => $invoice] + Arr::only($input, ['source', 'action', 'reason', 'vat', 'lines']);
        $token = Crypt::encryptString(json_encode([
            'scope' => $this->scope($company, $actor), 'expires' => now()->getTimestamp() + self::LIFETIME, 'review' => $review,
        ], JSON_THROW_ON_ERROR));
        abort_unless(Cache::add($this->key($token), true, self::LIFETIME), 503);

        return ['simulation' => true, 'sent' => false, 'review' => $review, 'token' => $token];
    }

    /** @return array<string,mixed> */
    public function finish(LegalEntity $company, User $actor, #[\SensitiveParameter] string $token): array
    {
        try {
            $data = base64_encode(base64_decode($token, true) ?: '') === $token
                ? json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (DecryptException|JsonException) {
            $data = null;
        }
        $key = $this->key($token);
        if (($data['scope'] ?? null) !== $this->scope($company, $actor)
            || $data['expires'] <= now()->getTimestamp()
            || Cache::lock($key.':lock', 10)->get(fn () => Cache::pull($key)) !== true) {
            throw ValidationException::withMessages(['token' => 'A simulação expirou ou já terminou. Volte a rever as opções.']);
        }

        $review = $data['review'];

        return $this->outcome($review, [
            'simulation' => true, 'documentNo' => $review['invoice']['number'],
            'actionResultCode' => $review['action'].'_OK', 'errorList' => [],
        ]);
    }

    /** @param array<string,mixed> $review
     * @param  array<string,mixed>  $fixture
     * @return array{simulation:true,sent:false,completed:bool,action:string,number:string}
     */
    public function outcome(array $review, array $fixture): array
    {
        $matched = ($fixture['simulation'] ?? null) === true
            && ($fixture['documentNo'] ?? null) === $review['invoice']['number']
            && ($fixture['actionResultCode'] ?? null) === $review['action'].'_OK'
            && Arr::get($fixture, 'errorList', []) === [];

        return [
            'simulation' => true, 'sent' => false, 'completed' => $matched,
            'action' => $review['action'], 'number' => $review['invoice']['number'],
        ];
    }

    /** @return array<string,mixed> */
    private function scope(LegalEntity $company, User $actor): array
    {
        return [
            'purpose' => 'agt-decision-simulation-only-v1', 'workspace' => $company->workspace_id,
            'company' => $company->public_id, 'nif' => $company->tax_identification_number,
            'actor' => $actor->id, 'session' => hash('sha256', session()->getId()),
        ];
    }

    private function key(#[\SensitiveParameter] string $token): string
    {
        return 'inbox-simulation:'.hash('sha256', $token);
    }
}
