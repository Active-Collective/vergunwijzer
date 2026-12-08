<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** prompt.uitslag werd nergens aangeroepen; de instelling gaat weg. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('app_setting_versions')->where('key', 'prompt.uitslag')->delete();
        DB::table('app_settings')->where('key', 'prompt.uitslag')->delete();
    }

    public function down(): void
    {
        // Niet terug te zetten; de tekst staat in de private repo.
    }
};
