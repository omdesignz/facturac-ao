<?php

namespace App\Models;

use App\ExpenseCategory;
use Carbon\CarbonImmutable;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $document_date
 * @property ExpenseCategory $category
 * @property CarbonImmutable|null $due_on
 * @property int $items_revision
 * @property list<array<string,mixed>>|null $item_suggestions
 * @property int $paid_minor
 * @property int|null $reminder_days
 */
#[Fillable([
    'workspace_id', 'legal_entity_id', 'supplier_id', 'imported_by', 'document_no', 'document_key', 'document_type',
    'document_date', 'currency_code', 'net_total_minor', 'tax_payable_minor', 'gross_total_minor', 'category', 'note',
])]
#[Hidden(['note', 'item_suggestions'])]
class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<LegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    /** @return HasMany<ExpensePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(ExpensePayment::class);
    }

    /** @return HasMany<ExpenseAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(ExpenseAttachment::class);
    }

    /** @return HasMany<ExpenseItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ExpenseItem::class);
    }

    public function outstandingMinor(): ?int
    {
        return $this->due_on === null && $this->paid_minor === 0 ? null : $this->gross_total_minor - $this->paid_minor;
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer', 'document_date' => 'immutable_date', 'category' => ExpenseCategory::class,
            'gross_total_minor' => 'integer', 'net_total_minor' => 'integer', 'tax_payable_minor' => 'integer',
            'note' => 'encrypted', 'due_on' => 'immutable_date', 'reminder_days' => 'integer',
            'paid_minor' => 'integer', 'payable_revision' => 'integer',
            'items_revision' => 'integer', 'item_suggestions' => 'encrypted:array',
        ];
    }
}
