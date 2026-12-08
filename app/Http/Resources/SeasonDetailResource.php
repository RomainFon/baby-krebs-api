<?php

namespace App\Http\Resources;

use App\Models\LeagueGame;
use App\Models\Player;
use App\Models\Season;
use App\Services\LeagueRatings;
use Illuminate\Http\Request;

/**
 * Saison complète : classement Elo, matchs (avec les gains de chacun) et
 * joueurs cités. Renvoyée par toutes les routes d'écriture de la ligue : le
 * client remplace son état sans fusion, comme pour les tournois.
 *
 * @mixin Season
 */
class SeasonDetailResource extends SeasonResource
{
    public function toArray(Request $request): array
    {
        $ratings = app(LeagueRatings::class)->compute($this->resource);
        $games = $this->games()->with('creator')
            ->orderByDesc('played_on')->orderByDesc('created_at')->orderByDesc('id')
            ->get();

        $playerIds = $games->flatMap(fn (LeagueGame $g) => array_merge(...array_values($g->sides())))
            ->merge(array_keys($ratings['players']))->unique()->values();
        $names = Player::query()->whereIn('id', $playerIds)->pluck('name', 'id');

        $ranking = collect($ratings['players'])
            ->map(fn (array $line, int $id) => ['player' => ['id' => $id, 'name' => $names[$id] ?? '?']] + $line
                + ['ranked' => $line['games'] >= LeagueRatings::MIN_GAMES])
            ->sortBy([['elo', 'desc'], ['games', 'desc']])
            ->values();

        // Duos : Elo du duo et synergie = Elo du duo − moyenne de l'Elo
        // général de ses 2 joueurs (> 0 : meilleurs ensemble que séparément).
        $duos = collect($ratings['duos'])
            ->map(function (array $line) use ($names, $ratings) {
                [$p1, $p2] = $line['players'];

                return ['players' => [
                    ['id' => $p1, 'name' => $names[$p1] ?? '?'],
                    ['id' => $p2, 'name' => $names[$p2] ?? '?'],
                ]] + $line + [
                    'synergy' => (int) round($line['elo'] - ($ratings['players'][$p1]['elo'] + $ratings['players'][$p2]['elo']) / 2),
                    'ranked' => $line['games'] >= LeagueRatings::MIN_GAMES,
                ];
            })
            ->sortBy([['elo', 'desc'], ['games', 'desc']])
            ->values();

        return parent::toArray($request) + [
            'games_count' => $games->count(),
            'ranking' => $ranking,
            'duos' => $duos,
            'players' => $playerIds->map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? '?'])->sortBy('name')->values(),
            'games' => $games->map(fn (LeagueGame $g) => [
                'id' => $g->id,
                'played_on' => $g->played_on->toDateString(),
                'a_keeper_id' => $g->a_keeper_id,
                'a_attacker_id' => $g->a_attacker_id,
                'b_keeper_id' => $g->b_keeper_id,
                'b_attacker_id' => $g->b_attacker_id,
                'score_a' => $g->score_a,
                'score_b' => $g->score_b,
                // Buts de chaque joueur (null : buteurs non saisis pour ce côté).
                'a_keeper_goals' => $g->a_keeper_goals,
                'a_attacker_goals' => $g->a_attacker_goals,
                'b_keeper_goals' => $g->b_keeper_goals,
                'b_attacker_goals' => $g->b_attacker_goals,
                'status' => $g->status,
                // Compte pour l'Elo (confirmé, ou validé faute de réponse en 48 h).
                'counted' => $g->isCounted(),
                // Validation automatique ; null pour une saisie anonyme (jamais toute seule).
                'auto_confirm_at' => $g->autoConfirmAt()?->toIso8601String(),
                // Saisi sans compte (ou par un compte hors du match).
                'anonymous' => $g->anonymous,
                // Côté de celui qui a saisi : c'est l'autre côté qui confirme.
                'created_side' => $g->creatorSide(),
                'created_by_name' => $g->creator?->name,
                // Gain de chaque joueur ({player_id: delta}), null s'il ne compte pas.
                'deltas' => isset($ratings['deltas'][$g->id]) ? (object) $ratings['deltas'][$g->id] : null,
            ]),
            'rules' => [
                'start' => LeagueRatings::START,
                'k' => LeagueRatings::K,
                'provisional_k' => LeagueRatings::PROVISIONAL_K,
                'provisional_games' => LeagueRatings::PROVISIONAL_GAMES,
                'min_games' => LeagueRatings::MIN_GAMES,
                'auto_confirm_hours' => LeagueGame::AUTO_CONFIRM_HOURS,
            ],
        ];
    }
}
