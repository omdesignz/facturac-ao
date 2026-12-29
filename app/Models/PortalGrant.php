<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PortalGrantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $opened_at
 * @property-read Customer $customer
 */
#[Fillable(['workspace_id', 'legal_entity_id', 'customer_id', 'issued_by', 'token_hash', 'code_hash', 'identity_hash', 'allow_quotes', 'show_bank', 'expires_at'])]
#[Hidden(['token_hash', 'code_hash', 'identity_hash', 'failed_attempts'])]
class PortalGrant extends Model
{
    /** @use HasFactory<PortalGrantFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return BelongsTo<Customer,$this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'allow_quotes' => 'boolean', 'show_bank' => 'boolean', 'failed_attempts' => 'integer',
            'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime', 'opened_at' => 'immutable_datetime',
        ];
    }
}
