<?php

namespace Database\Seeders;

use App\Models\MobileRequestReceipt;
use Illuminate\Database\Seeder;

/** Local recovery samples, deliberately excluded from normal deployment seeding. */
final class MobileRequestReceiptSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            MobileRequestReceipt::factory()->create();
        }
    }
}
