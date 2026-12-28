<?php

namespace App\Fiscal;

use App\FiscalOperationType;
use App\FiscalTaxType;
use App\Models\LegalEntity;
use App\TaxRegime;
use Illuminate\Validation\ValidationException;

/**
 * Tax treatments that the fiscal-document editor can safely submit to AGT.
 *
 * Catalogue items, quotes, recurring profiles and fiscal drafts all pass
 * through this vocabulary. Keeping the mapping here prevents a visible 14%
 * rate from being stored without the matching NOR code.
 */
enum SupportedTaxTreatment: string
{
    case VatNormal14 = 'IVA_NOR_14';
    case Hospitality = 'IVA_INT_7';
    case ListedGoods = 'IVA_RED_5';
    case Cabinda = 'IVA_RED_1';
    case Medicines = 'IVA_ISE_M11';
    case Wheelchairs = 'IVA_ISE_M12';
    case Books = 'IVA_ISE_M13';
    case Rent = 'IVA_ISE_M14';
    case Property = 'IVA_ISE_M15';
    case Transport = 'IVA_ISE_M17';
    case Finance = 'IVA_ISE_M18';
    case Insurance = 'IVA_ISE_M19';
    case Petroleum = 'IVA_ISE_M20';
    case Education = 'IVA_ISE_M21';
    case Health = 'IVA_ISE_M22';
    case Ambulance = 'IVA_ISE_M23';
    case Equipment = 'IVA_ISE_M24';
    case Export = 'IVA_ISE_M30';
    case ShipSupplies = 'IVA_ISE_M31';
    case AircraftSupplies = 'IVA_ISE_M32';
    case RescueSupplies = 'IVA_ISE_M33';
    case ShipsAndAircraft = 'IVA_ISE_M34';
    case Diplomatic = 'IVA_ISE_M35';
    case InternationalBodies = 'IVA_ISE_M36';
    case Treaties = 'IVA_ISE_M37';
    case InternationalPassengers = 'IVA_ISE_M38';
    case VatExemptSimplified = 'IVA_ISE_M00';
    case NotSubject = 'NS_M02';
    case VatExemptExclusion = 'IVA_ISE_M04';

    public function label(): string
    {
        return match ($this) {
            self::VatNormal14 => 'IVA · taxa normal (14%)',
            self::ShipSupplies => 'Isento · Abastecimento de navios elegíveis (M31)',
            self::AircraftSupplies => 'Isento · Abastecimento de aeronaves elegíveis (M32)',
            self::RescueSupplies => 'Isento · Abastecimento marítimo especial (M33)',
            self::ShipsAndAircraft => 'Isento · Embarcações e aeronaves elegíveis (M34)',
            self::Diplomatic => 'Isento · Bens para missões diplomáticas (M35)',
            self::InternationalBodies => 'Isento · Bens para organismos internacionais (M36)',
            self::Treaties => 'Isento · Bens abrangidos por tratados internacionais (M37)',
            self::InternationalPassengers => 'Isento · Transporte internacional de pessoas (M38)',
            self::Hospitality => '7% · hotelaria e restauração elegíveis',
            self::ListedGoods => '5% · alimentos e insumos agrícolas listados',
            self::Cabinda => '1% · bens do regime especial de Cabinda',
            self::Medicines => 'Isento · Medicamentos elegíveis (M11)',
            self::Wheelchairs => 'Isento · Cadeiras de rodas elegíveis (M12)',
            self::Books => 'Isento · Livros elegíveis (M13)',
            self::Rent => 'Isento · Locação de imóveis (M14)',
            self::Property => 'Isento · Transmissão de imóveis (M15)',
            self::Transport => 'Isento · Transporte colectivo de passageiros (M17)',
            self::Finance => 'Isento · Intermediação financeira elegível (M18)',
            self::Insurance => 'Isento · Seguros de saúde e vida elegíveis (M19)',
            self::Petroleum => 'Isento · Produtos petrolíferos listados (M20)',
            self::Education => 'Isento · Ensino em estabelecimento elegível (M21)',
            self::Health => 'Isento · Cuidados de saúde elegíveis (M22)',
            self::Ambulance => 'Isento · Transporte autorizado de doentes (M23)',
            self::Equipment => 'Isento · Equipamento médico listado (M24)',
            self::Export => 'Isento · Exportação de bens pelo vendedor (M30)',
            self::VatExemptSimplified => 'Isento · regime simplificado (M00)',
            self::NotSubject => 'Não sujeito (M02)',
            self::VatExemptExclusion => 'Isento · exclusão (M04)',
        };
    }

    public function taxType(): FiscalTaxType
    {
        return $this === self::NotSubject ? FiscalTaxType::NotSubject : FiscalTaxType::Vat;
    }

    public function taxCode(): ?string
    {
        return match ($this) {
            self::VatNormal14 => 'NOR',
            self::Hospitality => 'INT',
            self::ListedGoods, self::Cabinda => 'RED',
            self::NotSubject => null,
            default => 'ISE',
        };
    }

    public function percentage(): string
    {
        return match ($this) {
            self::VatNormal14 => '14',
            self::Hospitality => '7',
            self::ListedGoods => '5',
            self::Cabinda => '1',
            default => '0',
        };
    }

    public function exemptionCode(): ?string
    {
        return $this->percentage() === '0' ? substr($this->value, -3) : null;
    }

    public function operation(): ?string
    {
        return match ($this) {
            self::Hospitality => 'SHS',
            self::ListedGoods, self::Cabinda => 'TB',
            self::Rent => 'AS',
            self::Education => 'SE',
            self::Finance, self::Insurance => 'SIF',
            self::Health, self::Ambulance => 'SS',
            self::Transport, self::InternationalPassengers => 'STP',
            self::Medicines, self::Wheelchairs, self::Books, self::Property, self::Petroleum, self::Equipment, self::Export, self::ShipSupplies, self::AircraftSupplies, self::RescueSupplies, self::Diplomatic, self::InternationalBodies, self::Treaties => 'TB',
            default => null,
        };
    }

    public function permitsOperation(string $operation): bool
    {
        return $this === self::ShipsAndAircraft
            ? in_array($operation, ['TB', 'SG'], true)
            : $this->operation() === null || $this->operation() === $operation;
    }

    public function matchesKind(?string $kind): bool
    {
        return $kind === null || $this->operation() === null || ($kind === 'product') === ($this->operation() === 'TB');
    }

    /** @return list<string> */
    public static function reasons(): array
    {
        return array_values(array_filter(array_map(fn (self $tax): ?string => $tax->exemptionCode(), self::cases())));
    }

    public static function fromExemption(string $code): ?self
    {
        return $code === 'M02' ? self::NotSubject : self::tryFrom('IVA_ISE_'.$code);
    }

    public function reason(): ?string
    {
        return match ($this) {
            self::VatExemptSimplified => 'IVA - Regime Simplificado',
            self::VatExemptExclusion => 'IVA - Regime de Exclusão',
            self::NotSubject => 'Operação não sujeita a IVA',
            default => $this->exemptionArticle(),
        };
    }

    private function exemptionArticle(): ?string
    {
        $code = $this->exemptionCode();
        if ($code === null) {
            return null;
        }
        // The FE table numbers article 12 from M10 and article 15 from M30, including gaps for repealed exemptions.
        $id = (int) substr($code, 1);
        $article = $id >= 30 ? '15.º' : '12.º, n.º 1';
        $letter = chr(ord('a') + $id - ($id >= 30 ? 30 : 10));

        return "Isento de IVA - art. {$article}, al. {$letter}) do CIVA";
    }

    public static function forCompany(LegalEntity $entity): self
    {
        return match ($entity->tax_regime) {
            TaxRegime::General => self::VatNormal14,
            TaxRegime::Simplified => self::VatExemptSimplified,
            TaxRegime::Exclusion => self::VatExemptExclusion,
            null => throw ValidationException::withMessages(['tax_regime' => 'Confirme o regime de IVA nos dados da empresa.']),
        };
    }

    public function allowed(LegalEntity $entity): bool
    {
        return match ($entity->tax_regime) {
            TaxRegime::General => ! in_array($this, [self::VatExemptExclusion, self::VatExemptSimplified], true)
                && ($this !== self::Cabinda || $entity->establishments()->where('is_head_office', true)->where('province_code', 'CAB')->exists()),
            TaxRegime::Simplified => $this === self::VatExemptSimplified,
            TaxRegime::Exclusion => $this === self::VatExemptExclusion,
            null => false,
        };
    }

    /** @param array<string,mixed> $line */
    public static function fromLine(array $line): ?self
    {
        return self::fromComponents($line['tax_type'] ?? null, $line['tax_code'] ?? null, $line['tax_percentage'] ?? null, $line['tax_exemption_code'] ?? null);
    }

    /** @param list<array<string,mixed>> $lines */
    public static function assertLines(LegalEntity $entity, array $lines, string $field = 'tax.percentage'): void
    {
        foreach ($lines as $index => $line) {
            $tax = self::fromLine($line);
            if (! $tax?->allowed($entity) || ! $tax->permitsOperation($line['operation_type'] ?? 'SG')) {
                throw ValidationException::withMessages(["lines.{$index}.{$field}" => 'Reveja o IVA da linha '.($index + 1).'. O tratamento deve corresponder ao regime da empresa e ao tipo de operação.']);
            }
        }
    }

    public static function region(?string $code, int $basisPoints): string
    {
        return $code === 'RED' && $basisPoints === 100 ? 'AO-CAB' : 'AO';
    }

    /**
     * @return array{type: string, code: string|null, percentage: string, exemption_code: string|null}
     */
    public function profile(): array
    {
        return [
            'type' => $this->taxType()->value,
            'code' => $this->taxCode(),
            'percentage' => $this->percentage(),
            'exemption_code' => $this->exemptionCode(),
        ];
    }

    /**
     * @return list<array{value: string, label: string, operation: ?string, operations:list<string>, type: string, code: string|null, percentage: string, exemption_code: string|null}>
     */
    public static function options(LegalEntity $entity): array
    {
        return array_map(
            fn (self $treatment): array => [
                'value' => $treatment->value,
                'label' => $treatment->label(),
                'operation' => $treatment->operation(),
                'operations' => array_values(array_filter(array_column(FiscalOperationType::cases(), 'value'), $treatment->permitsOperation(...))),
                ...$treatment->profile(),
            ],
            array_values(array_filter(self::cases(), fn (self $tax): bool => $tax->allowed($entity))),
        );
    }

    public static function fromComponents(
        FiscalTaxType|string|null $type,
        ?string $code,
        mixed $percentage,
        ?string $exemptionCode,
    ): ?self {
        $type = $type instanceof FiscalTaxType ? $type->value : self::code($type);
        $code = self::code($code);
        $percentage = self::decimal($percentage);
        $exemptionCode = self::code($exemptionCode);

        foreach (self::cases() as $treatment) {
            if (
                $treatment->taxType()->value === $type
                && $treatment->taxCode() === $code
                && $treatment->percentage() === $percentage
                && $treatment->exemptionCode() === $exemptionCode
            ) {
                return $treatment;
            }
        }

        return null;
    }

    /**
     * Resolve older rows written before the UI always persisted the AGT code.
     *
     * Only an absent code is inferred. A contradictory explicit code remains
     * invalid instead of being silently rewritten.
     */
    public static function fromLegacyComponents(
        FiscalTaxType|string|null $type,
        ?string $code,
        mixed $percentage,
        ?string $exemptionCode,
    ): ?self {
        $strict = self::fromComponents($type, $code, $percentage, $exemptionCode);

        if ($strict instanceof self) {
            return $strict;
        }

        $type = $type instanceof FiscalTaxType ? $type->value : self::code($type);
        $code = self::code($code);
        $percentage = self::decimal($percentage);
        $exemptionCode = self::code($exemptionCode);

        if ($code !== null) {
            return null;
        }

        return match (true) {
            $type === 'IVA' && $percentage === '14' && $exemptionCode === null => self::VatNormal14,
            $type === 'IVA' && $percentage === '0' && $exemptionCode === 'M00' => self::VatExemptSimplified,
            $type === 'IVA' && $percentage === '0' && $exemptionCode === 'M04' => self::VatExemptExclusion,
            in_array($type, ['IVA', 'NS'], true)
                && $percentage === '0'
                && $exemptionCode === 'M02' => self::NotSubject,
            default => null,
        };
    }

    private static function code(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = mb_strtoupper(trim($value));

        return $value === '' ? null : $value;
    }

    private static function decimal(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = str_replace(',', '.', trim((string) $value));

        if (preg_match('/\A(?:0|[1-9]\d*)(?:\.\d+)?\z/', $value) !== 1) {
            return null;
        }

        $normalised = str_contains($value, '.')
            ? rtrim(rtrim($value, '0'), '.')
            : $value;

        return $normalised === '' ? '0' : $normalised;
    }
}
