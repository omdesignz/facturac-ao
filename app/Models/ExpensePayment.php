<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ExpensePaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $paid_on
 * @property CarbonImmutable|null $voided_at
 * @property int|null $voided_by
 */
#[Fillable(['expense_id', 'recorded_by', 'request_id', 'paid_on', 'amount_minor', 'reference'])]
#[Hidden(['reference', 'request_id', 'void_reason'])]
class ExpensePayment extends Model
{
    /** @use HasFactory<ExpensePaymentFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['paid_on' => 'immutable_date', 'amount_minor' => 'integer', 'reference' => 'encrypted',
            'voided_at' => 'immutable_datetime', 'void_reason' => 'encrypted'];
    }
}
