<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_setting_versions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->index();
            $table->longText('value');
            $table->string('bron', 20); // seed | scherm | herstel
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('notitie')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // Bestaande instellingen krijgen één startversie, zodat de geschiedenis compleet begint.
        foreach (DB::table('app_settings')->get() as $rij) {
            DB::table('app_setting_versions')->insert([
                'key' => $rij->key,
                'value' => $rij->value,
                'bron' => 'seed',
                'created_at' => $rij->updated_at ?? now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_setting_versions');
    }
};
