<?php

namespace Database\Factories;

use App\CatalogueItemType;
use App\Models\LegalEntity;
use App\Models\SupplyItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupplyItem> */
class SupplyItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory()->configured(),
            'workspace_id' => fn (array $a): int => LegalEntity::query()->whereKey($a['legal_entity_id'])->firstOrFail()->workspace_id,
            'name' => fake()->unique()->bothify('Artigo ???-####'), 'unit' => 'UN', 'type' => CatalogueItemType::Product,
            'identity' => fn (array $a): string => SupplyItem::identity($a['name'], $a['unit'], $a['type'] instanceof CatalogueItemType ? $a['type'] : CatalogueItemType::from($a['type'])),
        ];
    }
}
