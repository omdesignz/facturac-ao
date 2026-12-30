<?php

namespace App\Models;

use App\CompanyNifStatus;
use App\LegalEntityStatus;
use App\TaxRegime;
use Carbon\CarbonImmutable;
use Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property string $legal_name
 * @property string|null $trade_name
 * @property string|null $contact_phone
 * @property CompanyNifStatus|null $nif_lookup_status
 * @property string|null $tax_identification_number
 * @property TaxRegime|null $tax_regime
 * @property string|null $main_cae_code
 * @property LegalEntityStatus $status
 * @property string $country_code
 * @property string $currency_code
 * @property string|null $logo_path
 * @property string|null $bank_name
 * @property string|null $bank_account_holder
 * @property string|null $bank_account_number
 * @property string|null $bank_iban
 * @property string $timezone
 * @property CarbonImmutable|null $onboarding_completed_at
 * @property string|null $agt_taxpayer_public_key
 * @property CarbonImmutable|null $agt_key_proved_at
 * @property CarbonImmutable|null $agt_key_confirmed_at
 */
#[Fillable([
    'workspace_id',
    'legal_name',
    'trade_name',
    'tax_identification_number',
    'tax_regime',
    'main_cae_code',
    'status',
    'country_code',
    'currency_code',
    'logo_path',
    'bank_name',
    'bank_account_holder',
    'bank_account_number',
    'bank_iban',
    'timezone',
    'onboarding_completed_at',
])]
#[Hidden(['contact_phone', 'nif_lookup_status', 'agt_taxpayer_public_key', 'agt_key_proved_at', 'agt_key_confirmed_at'])]
class LegalEntity extends Model
{
    /** @use HasFactory<LegalEntityFactory> */
    use HasFactory, HasUlids, LogsActivity;

    protected static function booted(): void
    {
        static::updating(function (self $entity): void {
            if ($entity->isDirty(['tax_identification_number', 'workspace_id'])) {
                $entity->agt_taxpayer_public_key = null;
                $entity->agt_key_proved_at = null;
                $entity->agt_key_confirmed_at = null;
            }
        });
    }

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function vatObservationBinding(): string
    {
        return hash_hmac('sha256', $this->workspace_id.':'.$this->tax_identification_number, config('app.key'));
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return HasMany<Establishment, $this> */
    public function establishments(): HasMany
    {
        return $this->hasMany(Establishment::class);
    }

    /** @return HasMany<Supplier, $this> */
    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    /** @return HasMany<SupplyItem, $this> */
    public function supplyItems(): HasMany
    {
        return $this->hasMany(SupplyItem::class);
    }

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** @return HasMany<Customer, $this> */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    /** @return HasMany<CatalogueItem, $this> */
    public function catalogueItems(): HasMany
    {
        return $this->hasMany(CatalogueItem::class);
    }

    /** @return HasMany<PosRegister, $this> */
    public function posRegisters(): HasMany
    {
        return $this->hasMany(PosRegister::class);
    }

    /** @return HasMany<PosSession, $this> */
    public function posSessions(): HasMany
    {
        return $this->hasMany(PosSession::class);
    }

    /** @return HasMany<DataImport, $this> */
    public function dataImports(): HasMany
    {
        return $this->hasMany(DataImport::class);
    }

    /** @return HasMany<FiscalDocument, $this> */
    public function fiscalDocuments(): HasMany
    {
        return $this->hasMany(FiscalDocument::class);
    }

    /** @return HasMany<TransportDocument, $this> */
    public function transportDocuments(): HasMany
    {
        return $this->hasMany(TransportDocument::class);
    }

    /** @return HasMany<AgtConnection, $this> */
    public function agtConnections(): HasMany
    {
        return $this->hasMany(AgtConnection::class);
    }

    /** @return HasMany<FiscalSeries, $this> */
    public function fiscalSeries(): HasMany
    {
        return $this->hasMany(FiscalSeries::class);
    }

    /** @return HasMany<TransportDocumentSequence, $this> */
    public function transportDocumentSequences(): HasMany
    {
        return $this->hasMany(TransportDocumentSequence::class);
    }

    /** @return HasMany<AgtSubmission, $this> */
    public function agtSubmissions(): HasMany
    {
        return $this->hasMany(AgtSubmission::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('legal-entity')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_regime' => TaxRegime::class,
            'nif_lookup_status' => CompanyNifStatus::class,
            'status' => LegalEntityStatus::class,
            'onboarding_completed_at' => 'immutable_datetime',
            'agt_taxpayer_public_key' => 'encrypted',
            'agt_key_proved_at' => 'immutable_datetime',
            'agt_key_confirmed_at' => 'immutable_datetime',
        ];
    }
}
