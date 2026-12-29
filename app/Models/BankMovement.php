<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\BankMovementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $booked_on
 * @property CarbonImmutable|null $reviewed_at
 * @property int|null $reviewed_by
 */
#[Fillable(['workspace_id', 'legal_entity_id', 'batch_id', 'imported_by', 'account', 'account_key', 'booked_on',
    'amount_minor', 'currency_code', 'description', 'reference', 'fingerprint'])]
#[Hidden(['account', 'description', 'reference', 'note', 'fingerprint', 'label'])]
class BankMovement extends Model
{
    /** @use HasFactory<BankMovementFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'booked_on' => 'immutable_date', 'amount_minor' => 'integer', 'revision' => 'integer', 'reviewed_at' => 'immutable_datetime',
            'description' => 'encrypted', 'reference' => 'encrypted', 'account' => 'encrypted', 'label' => 'encrypted', 'note' => 'encrypted',
        ];
    }
}
