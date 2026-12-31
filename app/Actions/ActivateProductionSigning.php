<?php

namespace App\Actions;

use App\AgtConnectionCheckStatus;
use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\AgtOperation;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\ProductionSeriesAuthorization;
use App\Fiscal\Agt\SeriesOffices;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\Agt\TaxpayerLookup;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\LegalEntityStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\WorkspaceRole;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ActivateProductionSigning
{
    public function __construct(private ProductionSeriesAuthorization $authorization, private DeviceProducer $producer) {}

    /** @return array{LegalEntity,Establishment,?string,?AgtConnection,string} */
    public function target(string $workspace, bool $lock = false, ?User $actor = null, ?int $year = null, FiscalDocumentType $type = FiscalDocumentType::Invoice, ?string $establishment = null): array
    {
        if (($actor === null ? ! app()->runningInConsole() : ! DeviceProducer::enabled()) || ! app()->environment(['production', 'testing']) || config('app.debug')
            || AgtEnvironment::Production->isEnabled() || config('agt.default_environment') !== 'homologation') {
            throw new DomainException('A configuração exige produção com emissão desactivada.');
        }
        $tenant = Workspace::query()->where('public_id', $workspace)->when($lock, fn ($q) => $q->lockForUpdate())->sole();
        $entity = $tenant->legalEntities()->when($lock, fn ($q) => $q->lockForUpdate())->sole();
        $manager = $tenant->memberships()->where('is_active', true)
            ->whereIn('role', [WorkspaceRole::Owner, WorkspaceRole::Administrator])
            ->whereHas('user', fn ($query) => $query->whereNotNull('two_factor_confirmed_at')->whereNotNull('two_factor_secret'))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($manager === null || ! in_array($entity->status, [LegalEntityStatus::Configured, LegalEntityStatus::Active, LegalEntityStatus::Homologation], true)
            || ! TaxpayerLookup::eligible($entity->tax_identification_number)
            || LegalEntity::query()->where('tax_identification_number', $entity->tax_identification_number)->whereKeyNot($entity->id)->exists()) {
            throw new DomainException('Confira a empresa e o NIF antes de pedir a série.');
        }
        $key = $entity->agt_taxpayer_public_key;
        $existing = $entity->agtConnections()->where('environment', AgtEnvironment::Production)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($actor === null) {
            $office = $entity->establishments()->where('workspace_id', $tenant->id)->where('is_active', true)
                ->where('code', 'SEDE')->when($lock, fn ($q) => $q->lockForUpdate())->sole();
            $number = 'SEDE';
            if ($office->representatives_restricted) {
                throw new DomainException('Peça a série com um representante do estabelecimento.');
            }
        } else {
            [$office, $number] = SeriesOffices::resolve($entity, $establishment, $lock, $existing);
            EstablishmentRepresentatives::authorize($actor, $entity, $office);
        }
        if ($existing) {
            if (! $actor || ! $year
                || $entity->fiscalSeries()->where('environment', AgtEnvironment::Production)->where('document_type', $type)
                    ->where('establishment_id', $office->id)->where('series_year', $year)->exists()
                || $existing->deviceAuthorization($year, $type, $office) !== null) {
                throw new DomainException('Já existe uma autorização para esta série.');
            }
            $this->producer->assertBound($existing, $entity);
            $profile = $this->producer->profile() ?? throw new DomainException;
            if ($profile['software'] != $this->producer->software($existing) || $profile['software_public'] !== $existing->device_signing['software_public']
                || $profile['username'] !== $existing->basic_auth_username || $profile['password'] !== $existing->basic_auth_password) {
                throw new DomainException;
            }
            $key = $existing->device_signing['taxpayer_public'];
        } elseif ($entity->fiscalSeries()->where('environment', AgtEnvironment::Production)->exists()
            || $entity->fiscalDocuments()->where('environment', AgtEnvironment::Production)->exists()) {
            throw new DomainException('A empresa não está elegível para a primeira autorização.');
        }

        if ($actor !== null) {
            if ($existing) {
                // DeviceChallenge binds the password or fresh passkey assertion to this additional series.
                DeviceChallenge::authorizeAccount($actor, $entity);
            } else {
                DeviceChallenge::authorize($actor, $entity);
            }
            if ((! $existing && ! $entity->agt_key_confirmed_at) || ! $key || ! preg_match(SeriesOffices::NUMBER, $number)) {
                throw new DomainException('Confirme primeiro a chave da empresa com a AGT.');
            }
        }

        return [$entity, $office, $key, $existing, $number];
    }

    /** @param array<string,string> $packet */
    public function execute(string $workspace, string $binding, string $challenge, #[\SensitiveParameter] array $packet): FiscalSeries
    {
        [$entity, $office] = $this->target($workspace);
        $nif = (string) $entity->tax_identification_number;
        $receipt = $this->authorization->validate($packet, $workspace, $nif, $binding, $challenge);

        return $this->persist($entity, $office, $binding, $challenge, $packet, $receipt, null);
    }

    /**
     * @param  array<string,string>  $data
     * @param  array{authority:string,version:int}  $access
     */
    public function activateRequest(User $actor, LegalEntity $company, string $uuid, #[\SensitiveParameter] array $data, array $access): FiscalSeries
    {
        $workspace = $company->workspace->public_id;
        $type = FiscalDocumentType::from($data['document_type'] ?? 'FT');
        [$entity,$office,$key,,$number] = $this->target($workspace, false, $actor, (int) $data['year'], $type, $data['establishment'] ?? null);
        EstablishmentRepresentatives::assertCurrent($actor, $entity, $office, $access);
        $record = DB::table('agt_device_series_requests')->where('workspace_id', $entity->workspace_id)
            ->where('legal_entity_id', $entity->id)->where('submission_uuid', $uuid)->whereNull('activated_at')->whereNotNull('response')->sole();
        if ($record->establishment_id !== null ? $record->establishment_id !== $office->id : ! $office->is_head_office || $office->code !== $number) {
            throw new DomainException;
        }
        $profile = $this->producer->profile() ?? throw new DomainException;
        $packet = ['request' => Crypt::decryptString($record->request), 'response' => Crypt::decryptString($record->response),
            'taxpayer_public' => $key, 'software_public' => $profile['software_public'],
            'username' => $profile['username'], 'password' => $profile['password'], 'listing_signature' => $data['listing_signature'], 'proof' => $data['proof']];
        $receipt = $this->authorization->receipt($packet, $entity->tax_identification_number, $number, $type);
        if ($receipt['uuid'] !== $uuid || $receipt['year'] !== (int) $data['year'] || $company->agt_taxpayer_public_key !== $entity->agt_taxpayer_public_key
            || $receipt['software'] != $profile['software']) {
            throw new DomainException;
        }
        $binding = hash('sha256', implode(':', ['facturac.ao/agt/production/v1', $workspace, $entity->tax_identification_number,
            hash('sha256', $packet['request']), hash('sha256', $packet['response']), hash('sha256', $packet['taxpayer_public']), hash('sha256', $packet['software_public'])]));

        return $this->persist($entity, $office, $binding, $data['nonce'], $packet, $receipt, $actor, $number, $access);
    }

    /** @param array<string,string> $packet
     * @param  array{type:FiscalDocumentType,series:string, year:int, first:int, last:int, uuid:string, software:array<string,mixed>}  $receipt
     * @param  array{authority:string,version:int}|null  $access
     */
    private function persist(LegalEntity $entity, Establishment $office, string $binding, string $challenge, #[\SensitiveParameter] array $packet, array $receipt, ?User $actor, string $number = 'SEDE', ?array $access = null): FiscalSeries
    {
        $workspace = $entity->workspace->public_id;
        $nif = $entity->tax_identification_number;
        $product = $receipt['software']['softwareInfoDetail'];
        $connection = new AgtConnection([
            'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'environment' => AgtEnvironment::Production, 'schema_version' => '2.0',
            'basic_auth_username' => $packet['username'], 'basic_auth_password' => $packet['password'],
            'product_id' => $product['productId'], 'product_version' => $product['productVersion'], 'software_validation_number' => $product['softwareValidationNumber'],
            'establishment_number' => $number, 'software_key_reference' => 'attestation:'.$receipt['uuid'],
            'software_key_fingerprint' => hash('sha256', $packet['software_public']), 'taxpayer_key_reference' => 'device:'.$entity->public_id,
            'taxpayer_key_fingerprint' => hash('sha256', $packet['taxpayer_public']), 'configured_at' => now(),
        ]);
        $connection->device_signing = [
            'establishment' => $office->public_id, 'office' => $number,
            'workspace' => $workspace, 'nif' => $nif, 'type' => $receipt['type']->value, 'year' => (string) $receipt['year'], 'series' => $receipt['series'], 'binding' => $binding,
            'taxpayer_public' => $packet['taxpayer_public'], 'software_public' => $packet['software_public'],
            'request' => $packet['request'], 'response' => $packet['response'], 'challenge' => $challenge, 'proof' => $packet['proof'],
        ];
        $started = now();
        $confirmation = $this->authorization->confirm($connection, $receipt, $packet['listing_signature']);

        return DB::transaction(function () use ($workspace, $entity, $office, $connection, $receipt, $confirmation, $started, $binding, $actor, $number, $access): FiscalSeries {
            [$current, $selected,$verifiedKey,$existing,$currentNumber] = $this->target($workspace, true, $actor, $receipt['year'], $receipt['type'], $office->public_id);
            if ($actor !== null) {
                EstablishmentRepresentatives::assertCurrent($actor, $current, $selected, $access ?? throw new DomainException);
            }
            if ($current->agt_taxpayer_public_key !== $entity->agt_taxpayer_public_key || $currentNumber !== $number || ! $current->is($entity) || ! $selected->is($office) || $entity->tax_identification_number !== $current->tax_identification_number) {
                throw new DomainException('A identidade da empresa mudou durante a verificação.');
            }
            $authorization = $connection->device_signing;
            if ($actor && $verifiedKey !== $authorization['taxpayer_public']) {
                throw new DomainException;
            }
            if ($existing) {
                $connection = $existing;
                $records = $connection->device_signing;
                $records['additional'][$receipt['type']->value.':'.$receipt['year'].':'.$office->public_id] = array_intersect_key($authorization, array_flip(['type', 'year', 'establishment', 'office', 'series', 'binding', 'request', 'response', 'challenge', 'proof']));
                $connection->device_signing = $records;
            } else {
                $connection->status = AgtConnectionStatus::Verified;
                $connection->verified_at = now();
            }
            $connection->saveOrFail();
            $connection->checks()->create([
                'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'operation' => AgtOperation::ListSeriesProbe,
                'status' => AgtConnectionCheckStatus::Passed, 'probe_uuid' => (string) Str::uuid(), 'endpoint_path' => '/listarSeries',
                'request_body_sha256' => $confirmation['request'], 'response_body_sha256' => $confirmation['response'],
                'http_status' => 200, 'result_code' => $confirmation['result'], 'error_codes' => [], 'attempt_count' => 1,
                'started_at' => $started, 'completed_at' => now(), 'safe_message' => 'Série confirmada em produção com assinatura do representante.',
            ]);
            $series = $connection->fiscalSeries()->create([
                'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'establishment_id' => $office->id,
                'series_code' => $receipt['series'], 'series_year' => $receipt['year'], 'document_type' => $receipt['type'],
                'contingency_indicator' => FiscalSeriesContingency::Normal, 'invoicing_method' => 'FESF', 'status' => FiscalSeriesStatus::Open,
                'agt_creation_date' => $confirmation['date'], 'agt_first_document_no' => (string) $receipt['first'], 'agt_last_document_no' => (string) $receipt['last'],
                'first_authorized_number' => $receipt['first'], 'last_authorized_number' => $receipt['last'], 'next_number' => $receipt['first'], 'synchronized_at' => now(),
            ]);
            $stored = $connection->fresh();
            if ($stored === null || $stored->device_signing !== $connection->device_signing
                || ! hash_equals($connection->basic_auth_username, (string) $stored->basic_auth_username)
                || ! hash_equals($connection->basic_auth_password, (string) $stored->basic_auth_password)
                || (! $existing && $stored->submissions()->exists()) || $stored->deviceAuthorization($receipt['year'], $receipt['type'], $office)['binding'] !== $binding || $series->fresh()?->next_number !== $receipt['first']) {
                throw new DomainException('Não foi possível verificar os dados gravados.');
            }
            $activity = activity('agt-connection')->performedOn($series)->event('production-device-signing-activated')
                ->withProperties(['operator' => $actor === null ? 'production-console' : 'company-representative', 'actor_id' => $actor?->id, 'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id,
                    'environment' => 'production', 'connection_id' => $connection->id, 'series_code' => $series->series_code,
                    'submission_uuid' => $receipt['uuid'], 'establishment_id' => $office->id, 'receipt_binding' => $binding, 'document_type' => $receipt['type']->value, 'issuance_enabled' => $actor !== null && DeviceProducer::enabled() && $receipt['year'] === now('Africa/Luanda')->year,
                    'request_sha256' => hash('sha256', $authorization['request']), 'response_sha256' => hash('sha256', $authorization['response'])])
                ->log('Assinatura no dispositivo activada e série autorizada importada.');
            if ($activity === null) {
                throw new DomainException('O registo de auditoria é obrigatório.');
            }

            if ($actor !== null && DB::table('agt_device_series_requests')->where('submission_uuid', $receipt['uuid'])
                ->where('workspace_id', $entity->workspace_id)->where('legal_entity_id', $entity->id)
                ->where(fn ($query) => $query->where('establishment_id', $office->id)->orWhereNull('establishment_id'))
                ->whereNull('activated_at')->update(['establishment_id' => $office->id, 'activated_at' => now(), 'updated_at' => now()]) !== 1) {
                throw new DomainException;
            }

            return $series;
        });
    }
}
