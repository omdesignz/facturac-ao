<?php

namespace App\Actions;

use App\AgtConnectionCheckStatus;
use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\AgtOperation;
use App\Fiscal\Agt\ProductionSeriesAuthorization;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\LegalEntityStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\Workspace;
use App\WorkspaceRole;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ActivateProductionSigning
{
    public function __construct(private ProductionSeriesAuthorization $authorization) {}

    /** @return array{LegalEntity,Establishment} */
    public function target(string $workspace, bool $lock = false): array
    {
        if (! app()->runningInConsole() || ! app()->environment(['production', 'testing']) || config('app.debug')
            || AgtEnvironment::Production->isEnabled() || config('agt.default_environment') !== 'homologation') {
            throw new DomainException('A configuração exige produção com emissão desactivada.');
        }
        $tenant = Workspace::query()->where('public_id', $workspace)->when($lock, fn ($q) => $q->lockForUpdate())->sole();
        $entity = $tenant->legalEntities()->when($lock, fn ($q) => $q->lockForUpdate())->sole();
        $office = $entity->establishments()->where('workspace_id', $tenant->id)->where('is_active', true)
            ->where('code', 'SEDE')->when($lock, fn ($q) => $q->lockForUpdate())->sole();
        $manager = $tenant->memberships()->where('is_active', true)
            ->whereIn('role', [WorkspaceRole::Owner, WorkspaceRole::Administrator])
            ->whereHas('user', fn ($query) => $query->whereNotNull('two_factor_confirmed_at')->whereNotNull('two_factor_secret'))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($manager === null || ! in_array($entity->status, [LegalEntityStatus::Configured, LegalEntityStatus::Active, LegalEntityStatus::Homologation], true)
            || ! preg_match('/\A[0-9]{10}\z/', (string) $entity->tax_identification_number)
            || LegalEntity::query()->where('tax_identification_number', $entity->tax_identification_number)->whereKeyNot($entity->id)->exists()
            || $entity->agtConnections()->where('environment', AgtEnvironment::Production)->exists()
            || $entity->fiscalSeries()->where('environment', AgtEnvironment::Production)->exists()
            || $entity->fiscalDocuments()->where('environment', AgtEnvironment::Production)->exists()) {
            throw new DomainException('A empresa não está elegível para a primeira autorização.');
        }

        return [$entity, $office];
    }

    /** @param array<string,string> $packet */
    public function execute(string $workspace, string $binding, string $challenge, #[\SensitiveParameter] array $packet): FiscalSeries
    {
        [$entity, $office] = $this->target($workspace);
        $nif = (string) $entity->tax_identification_number;
        $receipt = $this->authorization->validate($packet, $workspace, $nif, $binding, $challenge);
        $product = $receipt['software']['softwareInfoDetail'];
        $connection = new AgtConnection([
            'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'environment' => AgtEnvironment::Production, 'schema_version' => '2.0',
            'basic_auth_username' => $packet['username'], 'basic_auth_password' => $packet['password'],
            'product_id' => $product['productId'], 'product_version' => $product['productVersion'], 'software_validation_number' => $product['softwareValidationNumber'],
            'establishment_number' => $office->code, 'software_key_reference' => 'attestation:'.$receipt['uuid'],
            'software_key_fingerprint' => hash('sha256', $packet['software_public']), 'taxpayer_key_reference' => 'device:'.$entity->public_id,
            'taxpayer_key_fingerprint' => hash('sha256', $packet['taxpayer_public']), 'configured_at' => now(),
        ]);
        $connection->device_signing = [
            'workspace' => $workspace, 'nif' => $nif, 'year' => (string) $receipt['year'], 'series' => $receipt['series'], 'binding' => $binding,
            'taxpayer_public' => $packet['taxpayer_public'], 'software_public' => $packet['software_public'],
            'request' => $packet['request'], 'response' => $packet['response'], 'challenge' => $challenge, 'proof' => $packet['proof'],
        ];
        $started = now();
        $confirmation = $this->authorization->confirm($connection, $receipt, $packet['listing_signature']);

        return DB::transaction(function () use ($workspace, $entity, $office, $connection, $receipt, $confirmation, $started, $binding): FiscalSeries {
            [$current, $headOffice] = $this->target($workspace, true);
            if (! $current->is($entity) || ! $headOffice->is($office) || $entity->tax_identification_number !== $current->tax_identification_number) {
                throw new DomainException('A identidade da empresa mudou durante a verificação.');
            }
            $connection->status = AgtConnectionStatus::Verified;
            $connection->verified_at = now();
            $connection->saveOrFail();
            $connection->checks()->create([
                'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'operation' => AgtOperation::ListSeriesProbe,
                'status' => AgtConnectionCheckStatus::Passed, 'probe_uuid' => (string) Str::uuid(), 'endpoint_path' => '/listarSeries',
                'request_body_sha256' => $confirmation['request'], 'response_body_sha256' => $confirmation['response'],
                'http_status' => 200, 'result_code' => $confirmation['result'], 'error_codes' => [], 'attempt_count' => 1,
                'started_at' => $started, 'completed_at' => now(), 'safe_message' => 'Série confirmada em produção com assinatura do representante. Emissão bloqueada.',
            ]);
            $series = $connection->fiscalSeries()->create([
                'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'establishment_id' => $office->id,
                'series_code' => $receipt['series'], 'series_year' => $receipt['year'], 'document_type' => FiscalDocumentType::Invoice,
                'contingency_indicator' => FiscalSeriesContingency::Normal, 'invoicing_method' => 'FESF', 'status' => FiscalSeriesStatus::Open,
                'agt_creation_date' => $confirmation['date'], 'agt_first_document_no' => (string) $receipt['first'], 'agt_last_document_no' => (string) $receipt['last'],
                'first_authorized_number' => $receipt['first'], 'last_authorized_number' => $receipt['last'], 'next_number' => $receipt['first'], 'synchronized_at' => now(),
            ]);
            $stored = $connection->fresh();
            if ($stored === null || $stored->device_signing !== $connection->device_signing
                || ! hash_equals($connection->basic_auth_username, (string) $stored->basic_auth_username)
                || ! hash_equals($connection->basic_auth_password, (string) $stored->basic_auth_password)
                || $stored->submissions()->exists() || $series->fresh()?->next_number !== $receipt['first']) {
                throw new DomainException('Não foi possível verificar os dados gravados.');
            }
            $activity = activity('agt-connection')->performedOn($series)->event('production-device-signing-activated')
                ->withProperties(['operator' => 'production-console', 'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id,
                    'environment' => 'production', 'connection_id' => $connection->id, 'series_code' => $series->series_code,
                    'submission_uuid' => $receipt['uuid'], 'receipt_binding' => $binding, 'issuance_enabled' => false,
                    'request_sha256' => hash('sha256', $stored->device_signing['request']), 'response_sha256' => hash('sha256', $stored->device_signing['response'])])
                ->log('Assinatura no dispositivo activada e série autorizada importada. Emissão bloqueada.');
            if ($activity === null) {
                throw new DomainException('O registo de auditoria é obrigatório.');
            }

            return $series;
        });
    }
}
