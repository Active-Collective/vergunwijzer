<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ApplicationCategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Herhaalbaar: een tweede `migrate --seed` voegt geen dubbele categorieën toe.
        foreach (['Vergunningsaanvraag', 'Indicatieverzoek'] as $naam) {
            DB::table('application_categories')->updateOrInsert(['name' => $naam]);
        }
    }
}
