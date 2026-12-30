<?php

namespace App;

enum CompanyNifStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Inactive = 'inactive';
    case RegimeMismatch = 'regime_mismatch';

    /** @param array{name:string,status:string,regime:?string}|null $record */
    public static function fromLookup(?array $record, ?string $regime): self
    {
        return match (true) {
            $record === null => self::Pending,
            $record['status'] !== 'A' => self::Inactive,
            $record['regime'] !== null && $regime !== $record['regime'] => self::RegimeMismatch,
            default => self::Active,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Por confirmar na AGT',
            self::Active => 'NIF activo na AGT',
            self::Inactive => 'NIF inactivo na AGT',
            self::RegimeMismatch => 'Regime de IVA divergente',
        };
    }
}
