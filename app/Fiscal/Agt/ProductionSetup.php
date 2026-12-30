<?php

namespace App\Fiscal\Agt;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Billing\SubscriptionAccess;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\SubscriptionFeature;

final readonly class ProductionSetup
{
    public function __construct(private SubscriptionAccess $access) {}

    public static function connection(?LegalEntity $entity): ?AgtConnection
    {
        return $entity?->agtConnections()->where('workspace_id', $entity->workspace_id)
            ->where('environment', AgtEnvironment::Production)
            ->whereNotNull('device_signing')
            ->first(['id', 'workspace_id', 'legal_entity_id', 'status', 'verified_at', 'establishment_number', 'taxpayer_key_fingerprint', 'device_signing']);
    }

    public static function verified(?AgtConnection $connection): bool
    {
        return $connection?->status === AgtConnectionStatus::Verified && $connection->verified_at !== null;
    }

    /** @return array<string,mixed> */
    public function forWorkspace(Workspace $workspace, User $user): array
    {
        $entity = $workspace->legalEntities()->oldest('id')->first();
        $office = $entity?->establishments()->where('is_head_office', true)->first();

        return $this->evaluate($entity, $office, $user, self::connection($entity));
    }

    public function destination(string $step, ?string $type = null, ?string $establishment = null): string
    {
        return match ($step) {
            'security' => route('settings.security'),
            'key' => route('agt.taxpayer-keys.show'),
            'series', 'permission', 'unavailable' => route('agt.connection.show'),
            'billing' => route('billing.show'),
            'draft' => route('invoices.create', array_filter(['type' => $type !== 'FT' ? $type : null, 'estabelecimento' => $establishment])),
            default => route('onboarding').'#company-profile',
        };
    }

    /** @return array{ready_for_draft:bool,ready_type:?string,ready_types:list<string>,ready_establishment:?string,production_ready:bool,environment:string,next_step:string,items:list<array{key:string,label:string,detail:string,done:bool}>} */
    public function evaluate(?LegalEntity $entity, ?Establishment $office, User $user, ?AgtConnection $connection, ?string $selectedSite = null): array
    {
        $today = now('Africa/Luanda');
        $verified = self::verified($connection);
        $profile = $entity?->onboarding_completed_at !== null && TaxpayerLookup::eligible($entity->tax_identification_number);
        $headOffice = $office?->is_head_office && $office->is_active && filled($office->code)
            && $office->legal_entity_id === $entity?->id && $office->workspace_id === $entity->workspace_id;
        $available = $profile && $verified && $headOffice ? $connection->fiscalSeries()
            ->where('workspace_id', $entity->workspace_id)->where('legal_entity_id', $entity->id)
            ->where('environment', AgtEnvironment::Production)->with('establishment')
            ->whereHas('establishment', fn ($query) => $query->where('is_active', true)
                ->when($selectedSite, fn ($site) => $site->where('public_id', $selectedSite)))
            ->whereIn('document_type', FiscalDocumentType::issuable())->where('series_year', $today->year)
            ->whereIn('status', [FiscalSeriesStatus::Open, FiscalSeriesStatus::InUse])
            ->where('contingency_indicator', FiscalSeriesContingency::Normal)->where('invoicing_method', 'FESF')
            ->whereColumn('next_number', '>=', 'first_authorized_number')->whereColumn('next_number', '<=', 'last_authorized_number')
            ->where(fn ($query) => $query->whereNull('last_document_date')->orWhereDate('last_document_date', '<=', $today->toDateString()))
            ->orderBy('id')->get(['document_type', 'series_code', 'establishment_id'])
            ->filter(fn (FiscalSeries $row): bool => ($connection->deviceAuthorization($today->year, $row->document_type, $row->establishment)['series'] ?? null) === $row->series_code)
            ->sortByDesc(fn (FiscalSeries $row): bool => $row->establishment_id === $office->id) : collect();
        $eligible = $available->pluck('document_type')->uniqueStrict()->values()->all();
        $readyType = collect(FiscalDocumentType::issuable())->first(fn (FiscalDocumentType $type): bool => in_array($type, $eligible, true));
        $readyOffice = $available->firstWhere('document_type', $readyType)?->establishment;
        $items = [
            ['key' => 'company', 'label' => 'Dados fiscais da empresa', 'done' => $profile],
            ['key' => 'office', 'label' => 'Estabelecimento', 'done' => $headOffice],
            ['key' => 'security', 'label' => 'Autenticação em dois passos', 'done' => $user->hasEnabledTwoFactorAuthentication()],
            ['key' => 'key', 'label' => 'Chave do representante', 'done' => $verified || (! $connection && $entity?->agt_key_confirmed_at !== null)],
            ['key' => 'series', 'label' => 'Série de '.$today->year, 'done' => $readyType !== null],
        ];
        $details = [
            'company' => 'Confirme o NIF, a actividade e a morada da empresa.',
            'office' => 'Confirme a sede da empresa.',
            'security' => 'Proteja a sua conta com autenticação em dois passos.',
            'key' => 'Verifique a chave do representante com a AGT.',
            'series' => 'Escolha o tipo de documento e uma série autorizada para o ano actual.',
        ];
        $items = array_map(fn (array $item): array => [...$item, 'detail' => $details[$item['key']]], $items);
        $next = collect($items)->firstWhere('done', false)['key'] ?? 'draft';
        if ($profile && (! $user->can('manageAgtConnection', $entity) || ! $user->can('create', FiscalDocument::class)
            || session()->has((string) config('impersonation.session.impersonator')))) {
            $next = 'permission';
        } elseif (in_array($next, ['key', 'series', 'draft'], true)) {
            if (($connection && ! $verified) || ($verified && ! DeviceProducer::enabled())) {
                $next = 'unavailable';
            } elseif ($next !== 'key' && ! $this->access->allows($entity->workspace_id, SubscriptionFeature::Invoicing)) {
                $next = 'billing';
            }
        }

        return ['ready_type' => $readyType?->value, 'ready_types' => array_column($eligible, 'value'),
            'ready_establishment' => $readyOffice?->is_head_office ? null : $readyOffice?->public_id,
            'ready_for_draft' => $next === 'draft', 'production_ready' => $next === 'draft',
            'environment' => 'production', 'next_step' => $next, 'items' => $items];
    }
}
