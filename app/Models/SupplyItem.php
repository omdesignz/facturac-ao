<?php

namespace App\Models;

use App\CatalogueItemType;
use Database\Factories\SupplyItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** @property CatalogueItemType $type */
#[Fillable(['legal_entity_id', 'workspace_id', 'catalogue_item_id', 'name', 'unit', 'type', 'identity'])]
#[Hidden(['identity'])]
class SupplyItem extends Model
{
    /** @use HasFactory<SupplyItemFactory> */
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

    /** @return BelongsTo<CatalogueItem, $this> */
    public function catalogueItem(): BelongsTo
    {
        return $this->belongsTo(CatalogueItem::class);
    }

    /** @return HasMany<ExpenseItem, $this> */
    public function purchases(): HasMany
    {
        return $this->hasMany(ExpenseItem::class);
    }

    public static function identity(string $name, string $unit, CatalogueItemType $type): string
    {
        return hash('sha256', json_encode([Str::lower(Str::squish($name)), Str::squish($unit), $type->value], JSON_THROW_ON_ERROR));
    }

    public function matches(CatalogueItem $item): bool
    {
        return $item->workspace_id === $this->workspace_id && $item->legal_entity_id === $this->legal_entity_id
            && $item->type === $this->type && $item->unit_of_measure === $this->unit;
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['type' => CatalogueItemType::class];
    }
}
