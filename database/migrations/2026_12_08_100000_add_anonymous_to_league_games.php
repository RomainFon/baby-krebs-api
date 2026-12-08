<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Saisie publique des matchs de ligue (demande du 2026-12-08) : un match saisi
// sans compte (ou par un compte hors du match) n'est jamais validé tout seul.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('league_games', function (Blueprint $table) {
            $table->boolean('anonymous')->default(false)->after('created_by');
        });
    }

    public function down(): void
    {
        Schema::table('league_games', function (Blueprint $table) {
            $table->dropColumn('anonymous');
        });
    }
};
