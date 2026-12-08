<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_advices', function (Blueprint $table) {
            // Gebruikt model en prompt-versies zoals de quick-scan die teruggeeft.
            $table->json('quickscan_meta')->nullable()->after('quickscan_request');
        });
    }

    public function down(): void
    {
        Schema::table('application_advices', function (Blueprint $table) {
            $table->dropColumn('quickscan_meta');
        });
    }
};
