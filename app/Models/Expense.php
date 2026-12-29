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

/**
 * @property CarbonImmutable $document_date
 * @property ExpenseCategory $category
 */
#[Fillable([
    'workspace_id', 'legal_entity_id', 'supplier_id', 'imported_by', 'document_no', 'document_key', 'document_type',
    'document_date', 'currency_code', 'net_total_minor', 'tax_payable_minor', 'gross_total_minor', 'category', 'note',
])]
#[Hidden(['note'])]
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

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer', 'document_date' => 'immutable_date', 'category' => ExpenseCategory::class,
            'gross_total_minor' => 'integer', 'net_total_minor' => 'integer', 'tax_payable_minor' => 'integer',
            'note' => 'encrypted',
        ];
    }
}
