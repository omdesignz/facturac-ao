<?php

namespace App\Models;

use App\Fiscal\Agt\SeriesOffices;
use Database\Factories\EstablishmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $legal_entity_id
 * @property string $code
 * @property string|null $agt_number
 * @property string $name
 * @property string $address_line
 * @property string|null $municipality
 * @property string $province_code
 * @property string $timezone
 * @property bool $is_head_office
 * @property bool $is_active
 * @property bool $representatives_restricted
 * @property int $representatives_version
 * @property-read Collection<int,WorkspaceMembership> $representatives
 * @property-read LegalEntity $legalEntity
 * @property-read bool|null $fiscal_series_exists
 * @property-read bool|null $fiscal_documents_exists
 * @property-read bool|null $transport_documents_exists
 * @property-read bool|null $quotes_exists
 * @property-read bool|null $recurring_invoices_exists
 */
#[Fillable([
    'workspace_id',
    'legal_entity_id',
    'code',
    'agt_number',
    'name',
    'address_line',
    'municipality',
    'province_code',
    'timezone',
    'is_head_office',
    'is_active',
])]
class Establishment extends Model
{
    /** @use HasFactory<EstablishmentFactory> */
    use HasFactory, HasUlids, LogsActivity;

    protected $attributes = [
        'representatives_restricted' => false,
        'representatives_version' => 0,
    ];

    protected static function booted(): void
    {
        static::updating(function (self $office): void {
            if (! $office->isDirty(['code', 'agt_number', 'is_active'])) {
                return;
            }
            if ($office->hasPendingSeriesRequest()) {
                throw ValidationException::withMessages(['code' => 'Há um pedido de série por confirmar. Aguarde antes de alterar o estabelecimento.']);
            }
            if ($office->isDirty(['code', 'agt_number']) && $office->fiscalSeries()->where('environment', 'production')->exists()) {
                if ($office->isDirty('code')) {
                    throw ValidationException::withMessages(['code' => 'Este código já identifica séries de produção.']);
                }
                $authorised = SeriesOffices::authorisedNumbers($office->legalEntity()->firstOrFail())[$office->public_id] ?? null;
                if ($authorised !== null && $office->agt_number !== $authorised) {
                    throw ValidationException::withMessages(['agt_number' => 'O número da agência já está associado a uma série de produção.']);
                }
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

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<LegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    /** @return BelongsToMany<WorkspaceMembership,$this> */
    public function representatives(): BelongsToMany
    {
        return $this->belongsToMany(WorkspaceMembership::class, 'establishment_representatives');
    }

    /** @return HasMany<FiscalSeries, $this> */
    public function fiscalSeries(): HasMany
    {
        return $this->hasMany(FiscalSeries::class);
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

    /** @return HasMany<Quote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    /** @return HasMany<RecurringInvoice, $this> */
    public function recurringInvoices(): HasMany
    {
        return $this->hasMany(RecurringInvoice::class);
    }

    /** @return HasMany<StockLevel, $this> */
    public function stockLevels(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }

    /**
     * Makes this the head office, standing the previous one down.
     *
     * One transaction because it is one decision: a moment with two head
     * offices, or none, is a moment where the AGT payload has no answer for
     * which address the company trades from.
     */
    public function makeHeadOffice(): void
    {
        DB::transaction(function (): void {
            static::query()
                ->where('legal_entity_id', $this->legal_entity_id)
                ->whereKeyNot($this->getKey())
                ->where('is_head_office', true)
                ->update(['is_head_office' => false]);

            $this->forceFill(['is_head_office' => true, 'is_active' => true])->save();
        });
    }

    /**
     * Whether anything already points here.
     *
     * A place that has issued documents, holds stock or owns a series cannot be
     * deleted — the documents must keep resolving where they were issued.
     */
    public function isReferenced(): bool
    {
        return $this->fiscalDocuments()->exists()
            || $this->transportDocuments()->exists()
            || $this->fiscalSeries()->exists()
            || $this->hasPendingSeriesRequest()
            || $this->quotes()->exists()
            || $this->recurringInvoices()->exists()
            || $this->stockLevels()->exists();
    }

    public function hasPendingSeriesRequest(): bool
    {
        return DB::table('agt_device_series_requests')->where(function ($query): void {
            $query->where('establishment_id', $this->id);
            if ($this->is_head_office || $this->getOriginal('is_head_office') || $this->getOriginal('code') === 'SEDE') {
                $query->orWhereNull('establishment_id');
            }
        })
            ->where('workspace_id', $this->workspace_id)->where('legal_entity_id', $this->legal_entity_id)
            ->whereNull('activated_at')->exists();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('establishment')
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
            'is_head_office' => 'boolean',
            'is_active' => 'boolean',
            'representatives_restricted' => 'boolean',
            'representatives_version' => 'integer',
        ];
    }
}
