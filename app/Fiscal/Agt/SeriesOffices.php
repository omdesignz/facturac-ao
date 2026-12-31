<?php

namespace App\Fiscal\Agt;

use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\LegalEntity;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/** The internal stock/location code is not an AGT agency number. */
final class SeriesOffices
{
    public const string NUMBER = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,199}\z/';

    /**
     * The filtered seriesInfo response need not repeat the agency. An explicit
     * echo must match exactly, including any leading zeroes in the registration.
     *
     * @param  array<string,mixed>  $data
     */
    public static function matches(array $data, string $expected): bool
    {
        if (! array_key_exists('establishmentNumber', $data)) {
            return true;
        }
        $number = $data['establishmentNumber'];

        return (is_string($number) || is_int($number)) && (string) $number === $expected;
    }

    /** @return Collection<int,Establishment> */
    public static function offices(LegalEntity $company, bool $lock = false): Collection
    {
        return $company->establishments()->where('workspace_id', $company->workspace_id)
            ->orderByDesc('is_head_office')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
    }

    /**
     * An earlier SEDE grant does not certify a newly entered agency number.
     *
     * @return array<string,string> Registered agency by establishment public ID.
     */
    public static function authorisedNumbers(LegalEntity $company): array
    {
        $connection = ProductionSetup::connection($company);
        $primary = $connection?->device_signing;
        if (! $primary) {
            return [];
        }

        $numbers = [];
        if (! isset($primary['establishment']) && filled($connection->establishment_number) && $connection->establishment_number !== 'SEDE') {
            $legacyId = $company->establishments()->where('workspace_id', $company->workspace_id)
                ->where('code', $connection->establishment_number)->value('public_id');
            if ($legacyId !== null) {
                $numbers[$legacyId] = $connection->establishment_number;
            }
        }
        foreach ([$primary, ...($primary['additional'] ?? [])] as $grant) {
            if (isset($grant['establishment'], $grant['office']) && $grant['office'] !== 'SEDE') {
                $numbers[$grant['establishment']] = $grant['office'];
            }
        }

        return $numbers;
    }

    public static function number(Establishment $office, bool $multiple, ?AgtConnection $connection = null): ?string
    {
        if (! $office->is_active) {
            return null;
        }
        if (filled($office->agt_number)) {
            return $office->agt_number;
        }
        if ($connection?->establishment_number === $office->code && $office->code !== 'SEDE'
            && ! isset($connection->device_signing['establishment'])) {
            return $office->code;
        }

        return ! $multiple && $office->is_head_office ? 'SEDE' : null;
    }

    /** @return array{Establishment,string} */
    public static function resolve(LegalEntity $company, ?string $publicId, bool $lock, ?AgtConnection $connection): array
    {
        $offices = self::offices($company, $lock);
        $multiple = $offices->count() > 1;
        if ($multiple && $publicId === null) {
            throw ValidationException::withMessages(['approval' => 'Escolha o estabelecimento para esta série.']);
        }
        $office = $publicId === null ? $offices->firstWhere('is_head_office', true) : $offices->firstWhere('public_id', $publicId);
        if (! $office || ! $office->is_active) {
            throw new DomainException;
        }
        $number = self::number($office, $multiple, $connection);
        if ($number === null || $offices->contains(fn (Establishment $other): bool => ! $other->is($office)
            && self::number($other, $multiple, $connection) === $number)) {
            throw ValidationException::withMessages(['approval' => 'Confirme o número da agência no Portal do Contribuinte e guarde-o em Estabelecimentos.']);
        }

        return [$office, $number];
    }

    /**
     * @param  array<string,int>  $blocked
     * @return list<array{id:string,name:string,code:string,number:?string,representative_required:bool}>
     */
    public static function options(LegalEntity $company, ?AgtConnection $connection = null, array $blocked = []): array
    {
        $offices = $company->relationLoaded('establishments') ? $company->establishments : self::offices($company);

        return array_values($offices->filter(fn (Establishment $office): bool => $office->is_active && $office->workspace_id === $company->workspace_id
            && $office->legal_entity_id === $company->id)->map(fn (Establishment $office): array => [
                'id' => $office->public_id, 'name' => $office->name, 'code' => $office->code,
                'number' => self::number($office, $offices->count() > 1, $connection),
                'representative_required' => isset($blocked[$office->public_id]),
            ])->all());
    }
}
