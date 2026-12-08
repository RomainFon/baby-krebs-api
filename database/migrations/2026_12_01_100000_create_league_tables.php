<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ligues (demande du 2026-11-30) : tout le monde se connecte par SSO
        // Microsoft. Les comptes existants restent admins ; les nouveaux sont
        // des joueurs, rattachés à un joueur (`players`) et sans mot de passe.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('email');
            $table->foreignId('player_id')->nullable()->unique()->after('is_admin')
                ->constrained()->nullOnDelete();
            $table->string('password')->nullable()->change();
        });
        DB::table('users')->update(['is_admin' => true]);

        // Une saison = un classement Elo qui repart de zéro.
        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedTinyInteger('target_score')->default(10);
            $table->timestamps();
        });

        // Match de ligue : 4 joueurs saisis directement à leur poste, sans
        // équipe. Compte pour l'Elo une fois confirmé par l'adversaire (ou
        // 48 h sans contestation, voir LeagueGame::scopeCounted).
        Schema::create('league_games', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->cascadeOnDelete();
            $table->date('played_on');
            $table->foreignId('a_keeper_id')->constrained('players')->restrictOnDelete();
            $table->foreignId('a_attacker_id')->constrained('players')->restrictOnDelete();
            $table->foreignId('b_keeper_id')->constrained('players')->restrictOnDelete();
            $table->foreignId('b_attacker_id')->constrained('players')->restrictOnDelete();
            $table->unsignedTinyInteger('score_a');
            $table->unsignedTinyInteger('score_b');
            $table->string('status', 16)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['season_id', 'played_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('league_games');
        Schema::dropIfExists('seasons');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('player_id');
            $table->dropColumn('is_admin');
        });
    }
};
