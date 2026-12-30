<?php

namespace App\Fiscal\Pos;

use App\AgtConnectionStatus;
use App\AgtEnvironment;
use App\Fiscal\Agt\ProductionSeries;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which series a POS sale at an establishment will be numbered from.
 *
 * The constraints are the invoice editor's own (open or in use, normal
 * contingency, software invoicing, numbers left, a verified AGT connection on
 * schema 2.0) narrowed to the selected document type, establishment and the
 * current fiscal year, since the issuing step refuses any other year.
 */
final class PosSeriesResolver
{
    /** @return array<int,array<string,array{id:string,code:string}>> */
    public function available(LegalEntity $company): array
    {
        $today = now('Africa/Luanda');
        $options = [];
        foreach (ProductionSeries::available($company, $today) as $series) {
            if (in_array($series->document_type, [FiscalDocumentType::InvoiceReceipt, FiscalDocumentType::SalesTicket], true)) {
                $options[$series->establishment_id][$series->document_type->value] = ['id' => $series->public_id, 'code' => $series->series_code];
            }
        }

        return $options;
    }

    /** Keep older mobile screens from recommending a second request for an already authorised series. */
    public static function approvalGuidance(LegalEntity $company, FiscalDocumentType $type, ?Establishment $site = null): ?string
    {
        $series = ProductionSeries::available($company, now('Africa/Luanda'))
            ->first(fn (FiscalSeries $row): bool => $row->document_type === $type
                && ($site === null || $row->establishment_id === $site->id));
        if (! $series) {
            return null;
        }

        return match ($type) {
            FiscalDocumentType::Invoice => 'A série FT deste estabelecimento exige aprovação do representante. Abra o rascunho em Documentos no navegador para rever e assinar.',
            FiscalDocumentType::CreditNote => 'A série NC deste estabelecimento exige aprovação do representante. Abra a factura em Documentos no navegador para preparar a nota de crédito.',
            default => 'Já existe uma série RG. Abra Documentos no navegador, escolha Recibo e confirme o estabelecimento. O representante aprova no dispositivo.',
        };
    }

    public function forEstablishment(LegalEntity $legalEntity, Establishment $establishment, FiscalDocumentType $type = FiscalDocumentType::InvoiceReceipt, ?string $environment = null): ?FiscalSeries
    {
        return $this->eligible($legalEntity, $establishment, $type, $environment)
            ->orderByDesc('series_year')
            ->orderBy('series_code')
            ->first();
    }

    public function exists(LegalEntity $legalEntity, Establishment $establishment, FiscalDocumentType $type = FiscalDocumentType::InvoiceReceipt, ?string $environment = null): bool
    {
        return $this->eligible($legalEntity, $establishment, $type, $environment)->exists();
    }

    /**
     * The till and phone must never fall back to test numbering when a company
     * signs on a device. Integrations name the environment of their credential.
     *
     * @return Builder<FiscalSeries>
     */
    private function eligible(LegalEntity $legalEntity, Establishment $establishment, FiscalDocumentType $type = FiscalDocumentType::InvoiceReceipt, ?string $environment = null): Builder
    {
        return FiscalSeries::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->where('establishment_id', $establishment->id)
            ->where('document_type', $type)
            ->where('series_year', (int) now('Africa/Luanda')->format('Y'))
            ->whereIn('status', [FiscalSeriesStatus::Open, FiscalSeriesStatus::InUse])
            ->where('contingency_indicator', FiscalSeriesContingency::Normal)
            ->where('invoicing_method', 'FESF')
            ->whereColumn('next_number', '<=', 'last_authorized_number')
            ->when($environment !== null, fn (Builder $query) => $query->where('environment', $environment))
            ->when($environment === null, fn (Builder $query) => $query->whereNotExists(
                fn ($devices) => $devices->selectRaw('1')->from('agt_connections')
                    ->whereColumn('agt_connections.legal_entity_id', 'fiscal_series.legal_entity_id')
                    ->whereColumn('agt_connections.workspace_id', 'fiscal_series.workspace_id')
                    ->where('agt_connections.environment', AgtEnvironment::Production)->whereNotNull('agt_connections.device_signing')
            ))
            ->whereHas('agtConnection', fn (Builder $query) => $query
                ->whereNull('device_signing')
                ->where('status', AgtConnectionStatus::Verified)
                ->where('schema_version', '2.0'));
    }
}
