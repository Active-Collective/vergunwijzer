<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // run shield seeder
        $this->call(ShieldSeeder::class);
        $this->call(ApplicationCategorySeeder::class);
    }
}
