<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ExpenseItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property CarbonImmutable|null $received_at */
#[Fillable([
    'workspace_id', 'legal_entity_id', 'expense_id', 'supply_item_id', 'recorded_by',
    'position', 'suggestion_key', 'quantity_milli', 'pack_milli', 'base_milli', 'net_minor',
])]
#[Hidden(['suggestion_key'])]
class ExpenseItem extends Model
{
    /** @use HasFactory<ExpenseItemFactory> */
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

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /** @return BelongsTo<SupplyItem, $this> */
    public function supplyItem(): BelongsTo
    {
        return $this->belongsTo(SupplyItem::class);
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'position' => 'integer', 'quantity_milli' => 'integer', 'pack_milli' => 'integer',
            'base_milli' => 'integer', 'net_minor' => 'integer', 'received_at' => 'immutable_datetime',
        ];
    }
}
