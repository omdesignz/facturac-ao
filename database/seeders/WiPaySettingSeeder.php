<?php

namespace Database\Seeders;

use App\Models\WiPaySetting;
use Illuminate\Database\Seeder;

class WiPaySettingSeeder extends Seeder
{
    /** Restore the empty default after a test database reset. Never replace a staff choice. */
    public function run(): void
    {
        WiPaySetting::query()->firstOrCreate(['id' => WiPaySetting::PLATFORM]);
    }
}
