<?php

namespace App\Support;

use App\AgtEnvironment;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\ProductionSeries;
use App\Fiscal\Agt\ProductionSeriesAuthorization;
use App\Fiscal\Agt\SeriesOffices;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\FiscalSeriesContingency;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

/** Reconcile only the nullable local reference. No credentials or signed payloads leave this service. */
final readonly class CompanySeriesReview
{
    public function __construct(
        private ProductionSeriesAuthorization $authorisation,
        private DeviceProducer $producer,
        private CanonicalJson $json,
    ) {}

    /** @return array{rows:list<array<string,mixed>>,pending:int,unmatched:int} */
    public function overview(LegalEntity $company): array
    {
        $connection = $company->agtConnections()->where('workspace_id', $company->workspace_id)
            ->where('environment', AgtEnvironment::Production)->whereNotNull('device_signing')->first();
        $requests = DB::table('agt_device_series_requests')->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->get()->keyBy('submission_uuid');
        $offices = SeriesOffices::offices($company);
        $rows = [];
        $unmatched = $requests->whereNotNull('activated_at')->whereNull('establishment_id')->count();
        foreach (ProductionSeries::forCompany($company, $connection) as $series) {
            $result = $this->check($series, $company, $offices, $requests->all());
            if ($result['state'] === 'repairable') {
                $unmatched--;
            }
            $rows[] = [
                'id' => $series->public_id, 'code' => $series->series_code,
                'type' => $series->document_type->value, 'year' => $series->series_year,
                'site' => $series->establishment->name, 'establishment' => $series->establishment->public_id,
                'state' => $result['state'], 'office' => $result['office'] ?? null,
                'revision' => $result['revision'] ?? null,
            ];
        }

        return ['rows' => $rows, 'pending' => $requests->whereNull('activated_at')->count(), 'unmatched' => max(0, $unmatched)];
    }

    public function repair(Workspace $workspace, string $companyId, string $seriesId, string $siteId, string $revision, User $staff): void
    {
        DB::transaction(function () use ($workspace, $companyId, $seriesId, $siteId, $revision, $staff): void {
            $workspace = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $company = $workspace->legalEntities()->where('public_id', $companyId)->lockForUpdate()->firstOrFail();
            $company->setRelation('workspace', $workspace);
            $offices = SeriesOffices::offices($company, true);
            $series = FiscalSeries::query()->where('workspace_id', $workspace->id)->where('legal_entity_id', $company->id)
                ->where('environment', AgtEnvironment::Production)->where('public_id', $seriesId)->lockForUpdate()->firstOrFail();
            $office = $offices->firstWhere('id', $series->establishment_id);
            $connection = $company->agtConnections()->where('workspace_id', $workspace->id)
                ->where('environment', AgtEnvironment::Production)->whereNotNull('device_signing')
                ->lockForUpdate()->findOrFail($series->agt_connection_id);
            abort_unless($office && $office->public_id === $siteId, 404);
            $series->setRelation('agtConnection', $connection)->setRelation('establishment', $office);
            $requests = DB::table('agt_device_series_requests')->where('workspace_id', $workspace->id)
                ->where('legal_entity_id', $company->id)->lockForUpdate()->get()->keyBy('submission_uuid');
            $result = $this->check($series, $company, $offices, $requests->all());
            if ($result['state'] !== 'repairable' || ! isset($result['revision'], $result['request']) || ! hash_equals($result['revision'], $revision)
                || DB::table('agt_device_series_requests')->where('workspace_id', $workspace->id)
                    ->where('legal_entity_id', $company->id)->where('id', $result['request'])
                    ->whereNotNull('activated_at')->whereNull('establishment_id')
                    ->update(['establishment_id' => $office->id, 'updated_at' => now()]) !== 1) {
                throw ValidationException::withMessages(['series' => 'A associação mudou ou não é inequívoca. Actualize a página e confira os dados com o representante.']);
            }

            $log = activity('support')->causedBy($staff)->performedOn($series)->event('series-request-establishment-restored')
                ->withProperties(['workspace_id' => $workspace->id, 'legal_entity_id' => $company->id, 'request_id' => $result['request'],
                    'previous_establishment_id' => null, 'establishment_id' => $office->id, 'environment' => 'production'])
                ->log('Associação original do pedido de série reposta a partir da autorização arquivada.');
            if ($log === null) {
                throw ValidationException::withMessages(['series' => 'Não foi possível registar a auditoria. Nada foi alterado.']);
            }
        });
    }

    /**
     * @param  Collection<int,Establishment>  $offices
     * @param  array<array-key,stdClass>  $requests
     * @return array{state:string,office?:string,revision?:string,request?:int}
     */
    private function check(FiscalSeries $series, LegalEntity $company, Collection $offices, #[\SensitiveParameter] array $requests): array
    {
        try {
            $connection = $series->agtConnection;
            $grant = ProductionSeries::grant($series) ?? throw new DomainException;
            $office = $grant['office'] ?? $connection->establishment_number;
            $site = $series->establishment;
            if (! is_string($office) || ! preg_match(SeriesOffices::NUMBER, $office)
                || $site->workspace_id !== $company->workspace_id || $site->legal_entity_id !== $company->id
                || (isset($grant['establishment']) ? $grant['establishment'] !== $site->public_id : $site->code !== $office)
                || ($office !== 'SEDE' && $site->agt_number !== null && $site->agt_number !== $office)
                || $offices->contains(fn (Establishment $other): bool => ! $other->is($site)
                    && ($other->agt_number === $office || $other->code === $office))) {
                throw new DomainException;
            }
            $this->producer->assertBound($connection, $company);
            $fields = json_decode($grant['request'], true, 8, JSON_THROW_ON_ERROR);
            $binding = $connection->device_signing;
            $references = 0;
            foreach ([$binding, ...($binding['additional'] ?? [])] as $entry) {
                $original = json_decode($entry['request'], true, 8, JSON_THROW_ON_ERROR);
                if ($entry['series'] === $series->series_code || $original['submissionUUID'] === $fields['submissionUUID']
                    || $entry['binding'] === $grant['binding']) {
                    $references++;
                }
            }
            if ($references !== 1) {
                throw new DomainException;
            }
            $record = $requests[$fields['submissionUUID']] ?? null;
            if ($record === null) {
                return ['state' => 'no_request'];
            }
            if (! $record->activated_at || ! $record->response || ! $record->created_at
                || $record->establishment_id !== null && $record->establishment_id !== $site->id
                || ! hash_equals($grant['request'], Crypt::decryptString($record->request))
                || ! hash_equals($grant['response'], Crypt::decryptString($record->response))) {
                throw new DomainException;
            }
            $nif = (string) $company->tax_identification_number;
            $scope = hash('sha256', $this->json->encode(['documentType' => $series->document_type->value,
                'establishmentNumber' => $office, 'seriesContingencyIndicator' => 'N',
                'seriesYear' => $series->series_year, 'taxRegistrationNumber' => $nif]));
            $binding = hash('sha256', implode(':', [
                'facturac.ao/agt/production/v1', $company->workspace->public_id, $nif, hash('sha256', $grant['request']),
                hash('sha256', $grant['response']), hash('sha256', $grant['taxpayer_public']), hash('sha256', $grant['software_public']),
            ]));
            $receipt = $this->authorisation->archivedReceipt($grant, $nif, $office, $series->document_type, CarbonImmutable::parse($record->created_at));
            if (! hash_equals($scope, $record->scope) || ! hash_equals($binding, $grant['binding'])
                || $receipt['year'] !== $series->series_year || $receipt['series'] !== $series->series_code
                || $receipt['uuid'] !== $record->submission_uuid || $series->invoicing_method !== 'FESF'
                || $series->contingency_indicator !== FiscalSeriesContingency::Normal
                || (string) $series->agt_first_document_no !== (string) $receipt['first'] || (string) $series->agt_last_document_no !== (string) $receipt['last']
                || $receipt['first'] !== $series->first_authorized_number || $receipt['last'] !== $series->last_authorized_number
                || $series->next_number !== ($series->last_issued_number ?? 0) + 1 || $series->next_number > $receipt['last'] + 1) {
                throw new DomainException;
            }
            if ($record->establishment_id !== null) {
                return ['state' => 'linked', 'office' => $office];
            }

            return ['state' => 'repairable', 'office' => $office, 'request' => $record->id,
                'revision' => hash('sha256', implode(':', [$record->id, $series->public_id, $site->public_id, $site->name, $binding]))];
        } catch (Throwable) {
            // Corrupt or incomplete encrypted evidence must stay private and cannot authorise a change.
            return ['state' => 'blocked'];
        }
    }
}
