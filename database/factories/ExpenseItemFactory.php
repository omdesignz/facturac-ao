<?php

namespace Database\Factories;

use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\SupplyItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExpenseItem> */
class ExpenseItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'expense_id' => Expense::factory(),
            'legal_entity_id' => fn (array $a): int => Expense::query()->whereKey($a['expense_id'])->firstOrFail()->legal_entity_id,
            'workspace_id' => fn (array $a): int => Expense::query()->whereKey($a['expense_id'])->firstOrFail()->workspace_id,
            'supply_item_id' => fn (array $a): int => SupplyItem::factory()->create(['legal_entity_id' => $a['legal_entity_id']])->id,
            'position' => 1, 'quantity_milli' => 2000, 'pack_milli' => 1000, 'base_milli' => 2000, 'net_minor' => 10000,
        ];
    }
}
