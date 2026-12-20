<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /**
     * Store the default settings, keeping the ones that are already set.
     */
    public function run(): void
    {
        $defaultSettings = [
            'site.name' => config('app.name'),
        ];

        foreach ($defaultSettings as $name => $value) {
            if (! Setting::hasValue($name)) {
                Setting::setValue($name, $value);
            }
        }
    }
}
