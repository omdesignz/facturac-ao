<?php

namespace App\Fiscal\Agt\Signing;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\Contracts\SigningKeyResolver;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\Models\AgtConnection;
use App\Models\FiscalDocument;

/** A Facturac reference for the exact taxpayer JWS. Never a SAF-T Hash or an AGT approval. */
final readonly class DocumentSignatureReference
{
    public function __construct(
        private DeviceSignature $verification,
        private FiscalDocumentPayloadBuilder $documents,
        private CanonicalJson $json,
        private SigningKeyResolver $keys,
    ) {}

    /** Only during finalisation. Reprints never consult a current connection or key. */
    public function verified(FiscalDocument $document, AgtConnection $connection): string
    {
        if ($document->environment !== AgtEnvironment::Production->value
            || $connection->environment !== AgtEnvironment::Production
            || $connection->status !== AgtConnectionStatus::Verified
            || $connection->verified_at === null
            || $document->agt_connection_id !== $connection->id
            || $document->workspace_id !== $connection->workspace_id
            || $document->legal_entity_id !== $connection->legal_entity_id
            || $document->legalEntity->id !== $connection->legal_entity_id
            || $document->legalEntity->workspace_id !== $connection->workspace_id
            || $document->payload_schema_version !== '2.0'
            || $connection->schema_version !== $document->payload_schema_version
            || blank($document->document_jws)) {
            throw $this->refusal();
        }

        try {
            $binding = $connection->device_signing;
            $public = $binding === null
                ? $this->keys->resolve((string) $connection->taxpayer_key_reference)->publicKeyPem
                : ($binding['taxpayer_public'] ?? null);
            if (! is_string($public)
                || ! hash_equals((string) $document->taxpayer_key_fingerprint, hash('sha256', $public))
                || ! hash_equals((string) $connection->taxpayer_key_fingerprint, (string) $document->taxpayer_key_fingerprint)) {
                throw $this->refusal();
            }

            $fields = $this->documents->signableObject($document);
            $compact = $document->document_jws;
            $this->verification->verifyJws($fields, $compact, $public);
            if (! hash_equals((string) $document->signable_payload_sha256, hash('sha256', $this->json->encode($fields)))
                || ! hash_equals((string) $document->document_payload_sha256, hash('sha256', $this->json->encode($this->documents->document($document))))) {
                throw $this->refusal();
            }
        } catch (SigningKeyUnavailable) {
            throw $this->refusal();
        }

        return 'FE-'.implode('-', str_split(strtoupper(substr(hash('sha256', $compact), 0, 16)), 4));
    }

    private function refusal(): FiscalFinalizationBlocked
    {
        return FiscalFinalizationBlocked::because('Não foi possível confirmar a assinatura electrónica deste documento. Nenhum número foi consumido.');
    }
}
