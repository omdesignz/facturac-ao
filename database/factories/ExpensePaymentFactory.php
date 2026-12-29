<?php

namespace Database\Factories;

use App\Models\Expense;
use App\Models\ExpensePayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ExpensePayment> */
class ExpensePaymentFactory extends Factory
{
    public function definition(): array
    {
        return ['expense_id' => Expense::factory(), 'request_id' => (string) Str::uuid(), 'paid_on' => today(), 'amount_minor' => 5000];
    }
}
