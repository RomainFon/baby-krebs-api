<?php

use App\Models\Tournament;
use App\Services\BracketBuilder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Nouvel ordre de la phase finale (demande du 2026-11-30) : Espoirs
        // tours 1, 2 et demi avant la finale Champions. Appliqué aux tournois
        // en cours ; les tournois terminés gardent leur numérotation.
        Tournament::query()
            ->whereIn('status', [Tournament::STATUS_GROUPS, Tournament::STATUS_BRACKET])
            ->each(fn (Tournament $t) => BracketBuilder::renumber($t));
    }

    public function down(): void
    {
        // Ordre de jeu uniquement : rien à annuler.
    }
};
