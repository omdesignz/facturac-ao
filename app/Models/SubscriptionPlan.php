<?php

namespace App\Models;

use App\SubscriptionInterval;
use Database\Factories\SubscriptionPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property int|null $subscription_package_id
 * @property string $code
 * @property string $name
 * @property string|null $summary
 * @property int $amount_minor
 * @property string $currency_code
 * @property SubscriptionInterval $interval
 * @property int $trial_days
 * @property list<string>|null $features
 * @property array{monthly_document_limit?: int|null, ...<string, int|string|bool|null>}|null $limits
 * @property bool $is_active
 * @property int $sort_order
 */
#[Fillable([
    'subscription_package_id',
    'code',
    'name',
    'summary',
    'amount_minor',
    'currency_code',
    'interval',
    'trial_days',
    'features',
    'limits',
    'is_active',
    'sort_order',
])]
class SubscriptionPlan extends Model
{
    /** @use HasFactory<SubscriptionPlanFactory> */
    use HasFactory, HasUlids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<SubscriptionPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPackage::class, 'subscription_package_id');
    }

    /** @return HasMany<WorkspaceSubscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(WorkspaceSubscription::class);
    }

    /** @return HasMany<SubscriptionCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(SubscriptionCharge::class);
    }

    public function monthlyDocumentLimit(): ?int
    {
        return $this->limits['monthly_document_limit'] ?? null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'interval' => SubscriptionInterval::class,
            'trial_days' => 'integer',
            'features' => 'array',
            'limits' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
