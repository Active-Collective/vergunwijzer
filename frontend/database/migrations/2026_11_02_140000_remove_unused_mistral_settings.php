<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Het Mistral-pad (POST /api/advies) bestaat niet meer; de instellingen die alleen daarvoor dienden gaan mee. */
return new class extends Migration
{
    private const SLEUTELS = [
        'prompt.filter', 'prompt.toets', 'prompt.eindadvies', 'prompt.eindadvies.in_strijd',
        'prompt.eindadvies.akkoord', 'llm.filter_model', 'llm.advies_model',
    ];

    public function up(): void
    {
        DB::table('app_setting_versions')->whereIn('key', self::SLEUTELS)->delete();
        DB::table('app_settings')->whereIn('key', self::SLEUTELS)->delete();
    }

    public function down(): void
    {
        // Niet terug te zetten; de teksten staan in de private repo.
    }
};
