<?php

namespace Database\Factories;

use App\Models\Expense;
use App\Models\ExpenseAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ExpenseAttachment> */
class ExpenseAttachmentFactory extends Factory
{
    public function definition(): array
    {
        return ['expense_id' => Expense::factory(), 'path' => 'evidence/'.Str::ulid(), 'extension' => 'pdf', 'bytes' => 1024, 'digest' => hash('sha256', (string) Str::uuid())];
    }
}
