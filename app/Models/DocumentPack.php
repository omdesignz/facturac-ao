<?php

namespace App\Models;

use App\Billing\SubscriptionCouponPricer;
use Database\Factories\DocumentPackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $public_id
 * @property int $quantity
 * @property int $amount_minor
 * @property bool $is_active
 * @property-read bool $charges_exists
 * @property int $revision
 */
#[Fillable(['quantity', 'amount_minor', 'is_active'])]
class DocumentPack extends Model
{
    /** @use HasFactory<DocumentPackFactory> */
    use HasFactory, HasUlids, LogsActivity;

    protected static function booted(): void
    {
        static::updating(function (self $pack): void {
            if ($pack->isDirty(['quantity', 'amount_minor', 'is_active'])) {
                $pack->revision++;
            }
        });
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return HasMany<SubscriptionCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(SubscriptionCharge::class);
    }

    public static function maximumAmountMinor(): int
    {
        return min(3_000_000_000, (int) config('billing.wipay.maximum_amount_minor'));
    }

    /** @return Builder<self> */
    public static function available(): Builder
    {
        return self::query()->where('is_active', true)->where('quantity', '>', 0)
            ->whereBetween('amount_minor', [SubscriptionCouponPricer::MINIMUM_CHARGE_MINOR, self::maximumAmountMinor()]);
    }

    /** @return array{public_id: string, quantity: int, amount_minor: int, revision: int} */
    public function offer(): array
    {
        return [
            'public_id' => $this->public_id,
            'quantity' => $this->quantity,
            'amount_minor' => $this->amount_minor,
            'revision' => $this->revision,
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('document-pack')
            ->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'amount_minor' => 'integer',
            'revision' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
