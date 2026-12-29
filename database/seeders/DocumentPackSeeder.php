<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DocumentPackSeeder extends Seeder
{
    /** Install the original offer once. Staff own all subsequent prices and quantities. */
    public function run(): void
    {
        if (DB::table('document_packs')->doesntExist()) {
            DB::table('document_packs')->insert([
                'public_id' => strtolower((string) Str::ulid()),
                'quantity' => 50,
                'amount_minor' => 150_000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
