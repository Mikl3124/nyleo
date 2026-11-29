<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Données du CERFA qui n'ont pas de champ propre (co-demandeur, emprise, surfaces, stationnement…). */
    public function up(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->json('cerfa_data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropColumn('cerfa_data');
        });
    }
};
