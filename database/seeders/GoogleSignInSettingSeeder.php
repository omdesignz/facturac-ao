<?php

namespace Database\Seeders;

use App\Models\GoogleSignInSetting;
use Illuminate\Database\Seeder;

class GoogleSignInSettingSeeder extends Seeder
{
    public function run(): void
    {
        GoogleSignInSetting::query()->firstOrCreate(['id' => GoogleSignInSetting::PLATFORM]);
    }
}
