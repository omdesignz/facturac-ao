<?php

namespace App\Fiscal\Agt;

use App\AgtEnvironment;
use App\FiscalDocumentType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/** Local availability is independent of permission to sign a particular document. */
final class ProductionSeries
{
    /** @return Collection<int,FiscalSeries> */
    public static function forCompany(LegalEntity $company, ?AgtConnection $connection, ?int $year = null): Collection
    {
        if ($connection === null || $connection->workspace_id !== $company->workspace_id
            || $connection->legal_entity_id !== $company->id || $connection->environment !== AgtEnvironment::Production) {
            return new Collection;
        }

        return $connection->fiscalSeries()->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->where('environment', AgtEnvironment::Production)
            ->whereIn('document_type', FiscalDocumentType::issuable())
            ->when($year !== null, fn ($query) => $query->where('series_year', $year))
            ->with('establishment')->orderByDesc('series_year')->orderBy('id')->get()
            ->each(fn (FiscalSeries $series) => $series->setRelation('agtConnection', $connection));
    }

    public static function canApprove(User $user, LegalEntity $company): bool
    {
        return $user->current_workspace_id === $company->workspace_id
            && $user->hasVerifiedEmail() && $user->hasEnabledTwoFactorAuthentication()
            && $user->can('manageAgtConnection', $company)
            && ! session()->has((string) config('impersonation.session.impersonator'))
            && DeviceProducer::enabled();
    }

    /** @return Collection<int,FiscalSeries> */
    public static function available(LegalEntity $company, CarbonInterface $today): Collection
    {
        $connection = ProductionSetup::connection($company);
        if (! ProductionSetup::verified($connection) || session()->has((string) config('impersonation.session.impersonator'))) {
            return new Collection;
        }

        return self::forCompany($company, $connection, $today->year)
            ->filter(fn (FiscalSeries $row): bool => self::status($row, $today) === 'available');
    }

    /** @return array<string,string>|null */
    public static function grant(FiscalSeries $series): ?array
    {
        $site = $series->establishment;
        $connection = $series->agtConnection;
        if ($series->environment !== AgtEnvironment::Production->value
            || $connection->environment !== AgtEnvironment::Production || $connection->schema_version !== '2.0'
            || $series->agt_connection_id !== $connection->id || $series->establishment_id !== $site->id
            || $series->workspace_id !== $connection->workspace_id || $series->legal_entity_id !== $connection->legal_entity_id
            || ! ProductionSetup::verified($connection)) {
            return null;
        }
        $grant = $connection->deviceAuthorization($series->series_year, $series->document_type, $site);

        if (($grant['series'] ?? null) !== $series->series_code
            || ! is_string($grant['request'] ?? null) || ! is_string($grant['response'] ?? null)) {
            return null;
        }
        $request = json_decode($grant['request'], true, 8);
        $response = json_decode($grant['response'], true, 8);
        $authorisation = $response['seriesFEResult'] ?? null;
        $number = $grant['office'] ?? $connection->establishment_number;
        if (! is_string($number) || ! is_array($authorisation)
            || ($request['establishmentNumber'] ?? null) !== $number
            || ($request['seriesYear'] ?? null) !== $series->series_year
            || ($request['documentType'] ?? null) !== $series->document_type->value
            || ($request['taxRegistrationNumber'] ?? null) !== ($grant['nif'] ?? null)
            || ! SeriesOffices::matches($response, $number) || ! SeriesOffices::matches($authorisation, $number)
            || ($authorisation['seriesCode'] ?? null) !== $series->series_code
            || ! in_array($authorisation['authorizedQuantity'] ?? null, [$series->last_authorized_number, (string) $series->last_authorized_number], true)
            || $series->first_authorized_number !== 1) {
            return null;
        }

        return $grant;
    }

    public static function status(FiscalSeries $series, CarbonInterface $today): string
    {
        return match (true) {
            ! $series->establishment->is_active => 'inactive',
            $series->status === FiscalSeriesStatus::Closed => 'closed',
            $series->series_year < $today->year => 'past',
            $series->contingency_indicator !== FiscalSeriesContingency::Normal, $series->invoicing_method !== 'FESF',
            ! in_array($series->document_type, FiscalDocumentType::issuable(), true),
            self::grant($series) === null => 'unconfirmed',
            $series->remainingNumbers() === 0 => 'exhausted',
            ! $series->canAllocate(), $series->next_number !== ($series->last_issued_number ?? 0) + 1 => 'unconfirmed',
            $series->series_year > $today->year => 'future',
            $series->last_document_date?->toDateString() > $today->toDateString() => 'unconfirmed',
            default => 'available',
        };
    }

    public static function label(string $status, int $year): string
    {
        return match ($status) {
            'available' => 'Disponível',
            'future' => 'A partir de 1 de Janeiro de '.$year,
            'inactive' => 'Estabelecimento inactivo',
            'closed' => 'Fechada',
            'past' => 'Ano anterior',
            'exhausted' => 'Numeração esgotada',
            default => 'Requer verificação',
        };
    }

    /** @return array{public_id:string,code:string,type:string,year:int,establishment:string,site:string,status:string,label:string} */
    public static function summary(FiscalSeries $series, CarbonInterface $today): array
    {
        $status = self::status($series, $today);

        return [
            'public_id' => $series->public_id, 'code' => $series->series_code, 'type' => $series->document_type->value,
            'year' => $series->series_year, 'establishment' => $series->establishment->public_id, 'site' => $series->establishment->name,
            'status' => $status, 'label' => self::label($status, $series->series_year),
        ];
    }

    public static function current(LegalEntity $company, Establishment $site, FiscalDocumentType $type): ?FiscalSeries
    {
        if (! $site->is_active || $site->workspace_id !== $company->workspace_id || $site->legal_entity_id !== $company->id) {
            return null;
        }
        $today = now('Africa/Luanda');
        $connection = ProductionSetup::connection($company);
        if (! ProductionSetup::verified($connection)) {
            return null;
        }
        $series = $connection->fiscalSeries()->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->where('establishment_id', $site->id)
            ->where('environment', AgtEnvironment::Production)->where('series_year', $today->year)
            ->where('document_type', $type)->get()
            ->filter(function (FiscalSeries $series) use ($connection, $site, $today): bool {
                $series->setRelation('agtConnection', $connection)->setRelation('establishment', $site);

                return self::status($series, $today) === 'available';
            });

        return $series->count() === 1 ? $series->first() : null;
    }
}
