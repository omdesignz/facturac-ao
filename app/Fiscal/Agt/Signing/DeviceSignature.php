<?php

namespace App\Fiscal\Agt\Signing;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use App\Models\FiscalDocument;
use OpenSSLAsymmetricKey;

final readonly class DeviceSignature
{
    public function __construct(private OpenSslJwsSigner $signer, private FiscalDocumentPayloadBuilder $documents) {}

    /**
     * A signature for one exact fiscal payload cannot authorize a different number or amount.
     * This method never allocates a number, issues a document or dispatches delivery.
     */
    public function document(AgtConnection $connection, FiscalDocument $document, string $signature): string
    {
        $binding = $connection->deviceAuthorization((int) $document->document_date->format('Y'), $document->document_type, $document->establishment);
        if ($connection->environment !== AgtEnvironment::Production || $connection->status !== AgtConnectionStatus::Verified
            || $connection->verified_at === null || $binding === null
            || ! $document->establishment->is_active || $document->establishment->id !== $document->establishment_id
            || $connection->workspace_id !== $document->workspace_id || $connection->legal_entity_id !== $document->legal_entity_id
            || $connection->id !== $document->agt_connection_id || $document->environment !== $connection->environment->value
            || ! in_array($document->document_type, FiscalDocumentType::issuable(), true)
            || $document->legalEntity->id !== $connection->legal_entity_id || $connection->workspace->public_id !== $binding['workspace']
            || $document->legalEntity->tax_identification_number !== $binding['nif']
            || $document->document_date->format('Y') !== $binding['year']
            || $document->fiscal_series_id === null || $document->issue_sequence === null
            || $document->document_no !== $document->document_type->value.' '.$binding['series'].'/'.$document->issue_sequence
            || ! $connection->fiscalSeries()->whereKey($document->fiscal_series_id)->where('series_code', $binding['series'])->where('document_type', $document->document_type)->where('environment', $document->environment)
                ->where('establishment_id', $document->establishment_id)->where('series_year', $binding['year'])
                ->where('first_authorized_number', '<=', $document->issue_sequence)->where('last_authorized_number', '>=', $document->issue_sequence)->exists()
            || ! hash_equals((string) $connection->taxpayer_key_fingerprint, hash('sha256', $binding['taxpayer_public']))) {
            throw new SigningKeyUnavailable('A assinatura não corresponde à empresa, série ou documento.');
        }

        return $this->complete($this->documents->signableObject($document), $binding['taxpayer_public'], $signature);
    }

    /** @param array<string,mixed> $fields */
    public function complete(array $fields, string $public, string $signature): string
    {
        $input = $this->signer->signingInput($fields);
        $bytes = base64_decode($signature, true);
        if (! is_string($bytes) || ! hash_equals(base64_encode($bytes), $signature)) {
            throw new SigningKeyUnavailable('Assinatura do dispositivo inválida.');
        }
        $this->verify($input, $bytes, $public);

        return $input.'.'.$this->signer->base64Url($bytes);
    }

    /** @param array<string,mixed> $expected */
    public function verifyJws(array $expected, string $compact, string $public): void
    {
        $input = $this->signer->signingInput($expected);
        $signature = base64_decode(strtr(substr($compact, strlen($input) + 1), '-_', '+/'), true);
        if (! is_string($signature) || ! hash_equals($input.'.'.$this->signer->base64Url($signature), $compact)) {
            throw new SigningKeyUnavailable('Os dados assinados não correspondem à autorização.');
        }
        $this->verify($input, $signature, $public);
    }

    public function verify(string $message, string $signature, string $public): void
    {
        $key = openssl_pkey_get_public($public);
        $details = $key instanceof OpenSSLAsymmetricKey ? openssl_pkey_get_details($key) : false;
        if (! is_array($details) || $details['key'] !== $public || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || $details['bits'] < max(2048, (int) config('agt.signing.minimum_rsa_bits')) || $details['bits'] > 8192
            || openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new SigningKeyUnavailable('A chave pública não confirmou a assinatura.');
        }
    }
}
