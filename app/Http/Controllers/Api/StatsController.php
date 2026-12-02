<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeagueGame;
use App\Models\Player;
use App\Services\PlayerStats;
use Illuminate\Http\JsonResponse;

/**
 * Chiffres "pour rire" de la page d'accueil, tous matchs confondus
 * (tournois + matchs de ligue comptés, toutes saisons).
 */
class StatsController extends Controller
{
    // En dessous, un petit échantillon ferait de n'importe qui le "meilleur
    // joueur" (relevé à 10 le 2026-12-03 avec les matchs de ligue).
    private const MIN_GAMES_FOR_RANKING = 10;

    public function index(PlayerStats $stats): JsonResponse
    {
        $names = Player::query()->pluck('name', 'id');
        $all = collect($stats->withLeague($stats->all()))->map(fn ($s, $id) => ['id' => $id, 'name' => $names[$id] ?? '?', ...$s]);

        $ranked = $all->where('played', '>=', self::MIN_GAMES_FOR_RANKING);
        if ($ranked->isEmpty()) {
            $ranked = $all->where('played', '>', 0);
        }

        $player = fn ($row) => $row ? ['id' => $row['id'], 'name' => $row['name'], 'stats' => collect($row)->except(['id', 'name'])] : null;
        $byRate = fn ($row) => [$row['win_rate'], $row['goal_diff'], $row['played']];

        // Gardiens classés à partir du même seuil de matchs (dans les cages).
        $keepers = $all->where('games_as_keeper', '>=', self::MIN_GAMES_FOR_RANKING);
        if ($keepers->isEmpty()) {
            $keepers = $all->where('games_as_keeper', '>', 0);
        }
        $perKeeperGame = fn ($r) => $r['goals_conceded_as_keeper'] / $r['games_as_keeper'];

        return response()->json(['data' => [
            'games_played' => $stats->games()->count() + LeagueGame::query()->counted()->count(),
            'best_player' => $player($ranked->sortByDesc($byRate)->first()),
            'worst_player' => $player($ranked->sortBy($byRate)->first()),
            // Vrai meilleur buteur dès que des buteurs ont été saisis, sinon le
            // joueur de l'équipe la plus prolifique.
            'top_scorer' => $player(
                $all->where('goals_scored', '>', 0)->sortByDesc('goals_scored')->first()
                ?? $all->where('played', '>', 0)->sortByDesc('goals_for')->first(),
            ),
            // Passoire : vrais gardiens dès que des gardiens ont été saisis,
            // sinon buts encaissés par l'équipe.
            'leakiest' => $player(
                $keepers->sortByDesc($perKeeperGame)->first()
                ?? $all->where('played', '>', 0)->sortByDesc(fn ($r) => $r['goals_against'] / $r['played'])->first(),
            ),
            'best_keeper' => $player($keepers->sortBy($perKeeperGame)->first()),
            'most_titles' => $player($all->where('titles', '>', 0)->sortByDesc('titles')->first()),
            // Le plus assidu, tournois + ligue (à égalité : le plus de victoires).
            'most_games' => $player($all->where('played', '>', 0)->sortByDesc(fn ($r) => [$r['played'], $r['wins']])->first()),
            'fanny_victim' => $player($all->where('fannys_taken', '>', 0)->sortByDesc('fannys_taken')->first()),
            'min_games_for_ranking' => self::MIN_GAMES_FOR_RANKING,
        ]]);
    }
}
