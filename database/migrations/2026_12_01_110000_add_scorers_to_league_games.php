<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Buteurs (demande du 2026-12-01), facultatifs par côté : si un côté
        // est saisi, gardien + attaquant = points de ce côté
        // (LeagueGameRequest). Une colonne par joueur, il y en a toujours 4.
        Schema::table('league_games', function (Blueprint $table) {
            $table->unsignedTinyInteger('a_keeper_goals')->nullable()->after('score_b');
            $table->unsignedTinyInteger('a_attacker_goals')->nullable()->after('a_keeper_goals');
            $table->unsignedTinyInteger('b_keeper_goals')->nullable()->after('a_attacker_goals');
            $table->unsignedTinyInteger('b_attacker_goals')->nullable()->after('b_keeper_goals');
        });
    }

    public function down(): void
    {
        Schema::table('league_games', function (Blueprint $table) {
            $table->dropColumn(['a_keeper_goals', 'a_attacker_goals', 'b_keeper_goals', 'b_attacker_goals']);
        });
    }
};
