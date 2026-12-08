<?php

namespace App\Services;

use App\Models\LeagueGame;
use App\Models\Season;

/**
 * Elo d'une saison de ligue, recalculé à la volée en rejouant dans l'ordre
 * les matchs qui comptent (confirmés ou validés au bout de 48 h) : corriger
 * ou supprimer un match recalcule tout, sans table de notes à maintenir.
 *
 * - Tout le monde part à START. Force d'un côté = moyenne de ses 2 joueurs,
 *   résultat attendu = formule Elo classique (400 points d'écart ≈ 10 contre 1).
 * - Gain d'un joueur = K × écart × (résultat − attendu), K plus fort pendant
 *   les PROVISIONAL_GAMES premiers matchs pour trouver vite son niveau.
 * - Écart de score : ×1 pour une victoire d'un but, ×2 pour une fanny.
 * - Classement à partir de MIN_GAMES matchs (« en placement » avant).
 * - Buteurs (facultatifs) : buts perso, par poste, et matchs où ils sont
 *   saisis (pour une moyenne honnête) ; sans effet sur l'Elo.
 * - Même calcul par poste : Elo attaquant / défenseur, la force d'un côté
 *   étant alors (Elo attaquant de l'attaquant + Elo défenseur du gardien) / 2.
 * - Elo des duos (demande du 2026-12-08) : chaque paire de joueurs, quel que
 *   soit le poste, a son Elo, qui part à START comme tout le monde (pas de la
 *   moyenne de ses joueurs : ça avantagerait les forts). La force d'en face
 *   est celle des adversaires en Elo individuel, plus fiable que l'Elo de
 *   leur duo, souvent nouveau. Même K (provisoire sur les premiers matchs du
 *   duo) et même écart de score. Classé à partir de MIN_GAMES matchs ensemble.
 */
class LeagueRatings
{
    public const START = 1000;

    public const K = 24;

    public const PROVISIONAL_K = 40;

    public const PROVISIONAL_GAMES = 10;

    public const MIN_GAMES = 5;

    /** @var array<int, array<string, mixed>> */
    private array $players = [];

    /** @var array<string, array<string, mixed>> Elo des duos, clé « petitId-grandId » */
    private array $duos = [];

    /** @var array<int, array<int, int>> gain de chaque joueur, par match */
    private array $deltas = [];

    /** @var array<int, list<array{game_id:int, played_on:string, elo:int}>> Elo général après chaque match, par joueur (courbe de la fiche joueur) */
    private array $history = [];

    /**
     * @return array{players: array<int, array<string, mixed>>, duos: array<string, array<string, mixed>>, deltas: array<int, array<int, int>>, history: array<int, list<array{game_id:int, played_on:string, elo:int}>>}
     */
    public function compute(Season $season): array
    {
        $this->players = [];
        $this->duos = [];
        $this->deltas = [];
        $this->history = [];

        $games = $season->games()->counted()
            ->orderBy('played_on')->orderBy('created_at')->orderBy('id')
            ->get();

        foreach ($games as $game) {
            $this->play($game, $season->target_score);
        }

        foreach ($this->players as &$line) {
            $line['elo'] = (int) round($line['elo']);
            foreach (['attacker', 'keeper'] as $post) {
                $line[$post]['elo'] = (int) round($line[$post]['elo']);
            }
        }
        unset($line);
        foreach ($this->duos as &$duo) {
            $duo['elo'] = (int) round($duo['elo']);
        }
        unset($duo);

        return ['players' => $this->players, 'duos' => $this->duos, 'deltas' => $this->deltas, 'history' => $this->history];
    }

    /** Résultat attendu du côté de force $ra face à $rb (entre 0 et 1). */
    public static function expected(float $ra, float $rb): float
    {
        return 1 / (1 + 10 ** (($rb - $ra) / 400));
    }

    /** Multiplicateur d'écart : 1 pour un but d'écart, 2 pour une fanny. */
    public static function margin(int $diff, int $target): float
    {
        return $target > 1 ? 1 + (abs($diff) - 1) / ($target - 1) : 1.0;
    }

    public static function kFactor(int $gamesPlayed): int
    {
        return $gamesPlayed < self::PROVISIONAL_GAMES ? self::PROVISIONAL_K : self::K;
    }

    private function play(LeagueGame $game, int $target): void
    {
        $margin = self::margin($game->score_a - $game->score_b, $target);
        $resultA = $game->score_a > $game->score_b ? 1.0 : 0.0;
        $sides = [
            'a' => ['keeper' => $game->a_keeper_id, 'attacker' => $game->a_attacker_id, 'for' => $game->score_a, 'against' => $game->score_b, 'result' => $resultA,
                'goals' => ['keeper' => $game->a_keeper_goals, 'attacker' => $game->a_attacker_goals]],
            'b' => ['keeper' => $game->b_keeper_id, 'attacker' => $game->b_attacker_id, 'for' => $game->score_b, 'against' => $game->score_a, 'result' => 1 - $resultA,
                'goals' => ['keeper' => $game->b_keeper_goals, 'attacker' => $game->b_attacker_goals]],
        ];
        foreach ($sides as $side) {
            $this->ensure($side['keeper']);
            $this->ensure($side['attacker']);
        }

        // Forces avant le match (général et par poste).
        $overall = [];
        $byPost = [];
        foreach ($sides as $key => $side) {
            $overall[$key] = ($this->players[$side['keeper']]['elo'] + $this->players[$side['attacker']]['elo']) / 2;
            $byPost[$key] = ($this->players[$side['keeper']]['keeper']['elo'] + $this->players[$side['attacker']]['attacker']['elo']) / 2;
        }

        foreach ($sides as $key => $side) {
            $other = $key === 'a' ? 'b' : 'a';
            $surprise = $side['result'] - self::expected($overall[$key], $overall[$other]);
            $postSurprise = $side['result'] - self::expected($byPost[$key], $byPost[$other]);
            $won = $side['result'] === 1.0;

            // Duo : sa force (Elo du duo) face aux adversaires en Elo individuel.
            $duo = &$this->duo($side['keeper'], $side['attacker']);
            $duoDelta = self::kFactor($duo['games']) * $margin
                * ($side['result'] - self::expected($duo['elo'], $overall[$other]));
            $duo['elo'] += $duoDelta;
            $duo['games']++;
            $duo['wins'] += (int) $won;
            $duo['losses'] += (int) ! $won;
            $duo['goals_for'] += $side['for'];
            $duo['goals_against'] += $side['against'];
            $duo['last_delta'] = (int) round($duoDelta);
            unset($duo);

            foreach (['keeper', 'attacker'] as $post) {
                $line = &$this->players[$side[$post]];

                $delta = self::kFactor($line['games']) * $margin * $surprise;
                $line['elo'] += $delta;
                $line['games']++;
                $line['wins'] += (int) $won;
                $line['losses'] += (int) ! $won;
                $line['goals_for'] += $side['for'];
                $line['goals_against'] += $side['against'];
                $line['last_delta'] = (int) round($delta);
                if (($goals = $side['goals'][$post]) !== null) {
                    $line['goals'] += $goals;
                    $line['games_with_goals']++;
                    $line["goals_as_{$post}"] += $goals;
                }
                $this->deltas[$game->id][$side[$post]] = (int) round($delta);
                $this->history[$side[$post]][] = [
                    'game_id' => $game->id,
                    'played_on' => $game->played_on->toDateString(),
                    'elo' => (int) round($line['elo']),
                ];

                $postLine = &$line[$post];
                $postLine['elo'] += self::kFactor($postLine['games']) * $margin * $postSurprise;
                $postLine['games']++;
                $postLine['wins'] += (int) $won;

                unset($line, $postLine);
            }
        }
    }

    /** Clé d'un duo, indépendante des postes. */
    public static function duoKey(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }

    /** @return array<string, mixed> */
    private function &duo(int $a, int $b): array
    {
        $this->duos[self::duoKey($a, $b)] ??= [
            'players' => [min($a, $b), max($a, $b)],
            'elo' => (float) self::START,
            'games' => 0,
            'wins' => 0,
            'losses' => 0,
            'goals_for' => 0,
            'goals_against' => 0,
            'last_delta' => null,
        ];

        return $this->duos[self::duoKey($a, $b)];
    }

    private function ensure(int $playerId): void
    {
        $post = ['elo' => (float) self::START, 'games' => 0, 'wins' => 0];
        $this->players[$playerId] ??= [
            'elo' => (float) self::START,
            'games' => 0,
            'wins' => 0,
            'losses' => 0,
            'goals_for' => 0,
            'goals_against' => 0,
            'last_delta' => null,
            // Buts perso (matchs avec buteurs saisis seulement).
            'goals' => 0,
            'games_with_goals' => 0,
            'goals_as_keeper' => 0,
            'goals_as_attacker' => 0,
            'attacker' => $post,
            'keeper' => $post,
        ];
    }
}
