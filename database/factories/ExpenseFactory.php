<?php

namespace Database\Factories;

use App\ExpenseCategory;
use App\Models\Expense;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Expense> */
class ExpenseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'supplier_id' => Supplier::factory(),
            'workspace_id' => fn (array $attributes): int => Supplier::query()->whereKey($attributes['supplier_id'])->firstOrFail()->workspace_id,
            'legal_entity_id' => fn (array $attributes): int => Supplier::query()->whereKey($attributes['supplier_id'])->firstOrFail()->legal_entity_id,
            'document_no' => 'FT DEMO/'.fake()->unique()->numerify('######'),
            'document_key' => fn (array $attributes): string => $attributes['document_no'],
            'document_type' => 'FT', 'document_date' => today(), 'currency_code' => 'AOA',
            'net_total_minor' => 10000, 'tax_payable_minor' => 1400, 'gross_total_minor' => 11400,
            'category' => ExpenseCategory::Uncategorised,
        ];
    }
}
