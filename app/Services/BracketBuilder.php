<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Pool;
use App\Models\Tournament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Génère le squelette de la phase finale en double élimination, dès le tirage
 * au sort : les matchs existent avec des places qualificatives ("1er poule A")
 * qui seront remplies à la fin des poules.
 *
 * Fonctionnement par "sources" : une source est soit une place de poule
 * (seed), soit le gagnant / le perdant d'un match. Apparier deux sources crée
 * un match ; une source sans adversaire (exempt) passe telle quelle au tour
 * suivant, sans match fantôme.
 *
 * - Winner bracket : les `wb_per_group` premiers de chaque poule, tableau
 *   classique (puissance de 2, exemptions pour les meilleures têtes de série).
 * - Loser bracket : les `lb_per_group` suivants y entrent directement. Avant
 *   chaque arrivée de perdants du winner bracket, le loser bracket est réduit
 *   au même nombre d'équipes, puis chaque survivant affronte un "descendu".
 * - Grande finale : un seul match, vainqueur WB contre vainqueur LB.
 */
class BracketBuilder
{
    /** @var list<array<string, mixed>> */
    private array $specs = [];

    /** @var array<string, int> compteur de position par stage+round */
    private array $positions = [];

    /**
     * @param  Collection<int, Pool>  $pools  triées par position
     */
    public function build(Tournament $tournament, Collection $pools, int $firstNumber): void
    {
        $this->specs = [];
        $this->positions = [];

        $poolNames = $pools->pluck('name')->values()->all();

        $wbSeeds = $this->seedsFor($poolNames, 1, $tournament->wb_per_group);
        $lbSeeds = $this->seedsFor($poolNames, $tournament->wb_per_group + 1, $tournament->lb_per_group);

        // ---- Winner bracket
        $current = $this->bracketOrder($wbSeeds);
        $dropsByRound = [];
        $round = 0;
        while (count($current) > 1) {
            $round++;
            $next = [];
            $drops = [];
            foreach (array_chunk($current, 2) as [$a, $b]) {
                if ($a && $b) {
                    $index = $this->addSpec(Game::STAGE_WINNER, $round, $a, $b);
                    $next[] = $this->winnerOf($index, $round);
                    $drops[] = $this->loserOf($index);
                } else {
                    $next[] = $a ?? $b;
                    $drops[] = null;
                }
            }
            $dropsByRound[] = $drops;
            $current = $next;
        }
        $wbChampion = $current[0] ?? null;

        // ---- Loser bracket
        $current = $this->bracketOrder($lbSeeds);
        foreach ($dropsByRound as $drops) {
            if ($this->isEmpty($current)) {
                $current = $drops;

                continue;
            }
            while (count($current) > count($drops)) {
                $current = $this->pairLoserRound($current);
            }
            while (count($drops) > count($current)) {
                $drops = $this->pairLoserRound($drops);
            }
            // Croisement : le perdant du dernier match WB affronte le
            // survivant du premier match LB, pour éviter de rejouer trop tôt
            // une affiche déjà vue.
            $drops = array_reverse($drops);
            $merged = [];
            foreach ($current as $i => $source) {
                $merged[] = $source;
                $merged[] = $drops[$i];
            }
            $current = $this->pairLoserRound($merged);
        }
        while (count($current) > 1) {
            $current = $this->pairLoserRound($current);
        }
        $lbChampion = $current[0] ?? null;

        // ---- Grande finale
        if ($wbChampion && $lbChampion) {
            $this->addSpec(Game::STAGE_FINAL, 1, $wbChampion, $lbChampion);
        }

        $this->persist($tournament, $firstNumber);
    }

    /**
     * Places qualificatives triées par niveau : tous les 1ers (A, B, ...),
     * puis tous les 2es, etc.
     *
     * @return list<array<string, mixed>>
     */
    private function seedsFor(array $poolNames, int $fromRank, int $count): array
    {
        $seeds = [];
        for ($rank = $fromRank; $rank < $fromRank + $count; $rank++) {
            foreach ($poolNames as $name) {
                $seeds[] = ['type' => 'seed', 'seed' => "{$name}:{$rank}", 'depth' => 0];
            }
        }

        return $seeds;
    }

    /**
     * Placement classique d'un tableau (1 contre 8, 4 contre 5...) sur la
     * puissance de 2 supérieure ; les cases sans tête de série valent null
     * (exemption). Avec 2 poules : 1A-2B et 1B-2A, comme dans l'exemple.
     *
     * @return list<array<string, mixed>|null>
     */
    private function bracketOrder(array $seeds): array
    {
        $n = count($seeds);
        if ($n === 0) {
            return [];
        }

        $order = [1];
        while (count($order) < $n) {
            $size = count($order) * 2;
            $next = [];
            foreach ($order as $s) {
                $next[] = $s;
                $next[] = $size + 1 - $s;
            }
            $order = $next;
        }

        return array_map(fn ($s) => $seeds[$s - 1] ?? null, $order);
    }

    private function pairLoserRound(array $sources): array
    {
        $next = [];
        foreach (array_chunk($sources, 2) as $pair) {
            [$a, $b] = [$pair[0] ?? null, $pair[1] ?? null];
            if ($a && $b) {
                $round = max($a['depth'], $b['depth']) + 1;
                $index = $this->addSpec(Game::STAGE_LOSER, $round, $a, $b);
                $next[] = $this->winnerOf($index, $round);
            } else {
                $next[] = $a ?? $b;
            }
        }

        return $next;
    }

    private function isEmpty(array $sources): bool
    {
        return count(array_filter($sources)) === 0;
    }

    private function winnerOf(int $index, int $round): array
    {
        return ['type' => 'winner', 'index' => $index, 'depth' => $round];
    }

    private function loserOf(int $index): array
    {
        // Un perdant du WB arrive "neuf" dans le LB : profondeur 0, le
        // numéro de tour LB ne dépend que des matchs déjà joués dans le LB.
        return ['type' => 'loser', 'index' => $index, 'depth' => 0];
    }

    private function addSpec(string $stage, int $round, array $a, array $b): int
    {
        $key = "{$stage}:{$round}";
        $this->positions[$key] = ($this->positions[$key] ?? 0) + 1;

        $index = count($this->specs);
        $this->specs[] = [
            'stage' => $stage,
            'round' => $round,
            'position' => $this->positions[$key],
            'seed_a' => null,
            'seed_b' => null,
            'winner_to' => null,
            'loser_to' => null,
        ];

        foreach (['a' => $a, 'b' => $b] as $slot => $source) {
            match ($source['type']) {
                'seed' => $this->specs[$index]["seed_{$slot}"] = $source['seed'],
                'winner' => $this->specs[$source['index']]['winner_to'] = [$index, $slot],
                'loser' => $this->specs[$source['index']]['loser_to'] = [$index, $slot],
            };
        }

        return $index;
    }

    private function persist(Tournament $tournament, int $firstNumber): void
    {
        $indexes = self::playOrder(array_map(fn (array $spec) => [
            'stage' => $spec['stage'],
            'round' => $spec['round'],
            'position' => $spec['position'],
            'loser_to' => $spec['loser_to'][0] ?? null,
        ], $this->specs));

        $ids = [];
        $number = $firstNumber;
        foreach ($indexes as $i) {
            $spec = $this->specs[$i];
            $ids[$i] = Game::create([
                'tournament_id' => $tournament->id,
                'number' => $number++,
                'stage' => $spec['stage'],
                'round' => $spec['round'],
                'position' => $spec['position'],
                'seed_a' => $spec['seed_a'],
                'seed_b' => $spec['seed_b'],
            ])->id;
        }

        foreach ($this->specs as $i => $spec) {
            $links = [];
            if ($spec['winner_to']) {
                $links['winner_to_game_id'] = $ids[$spec['winner_to'][0]];
                $links['winner_to_slot'] = $spec['winner_to'][1];
            }
            if ($spec['loser_to']) {
                $links['loser_to_game_id'] = $ids[$spec['loser_to'][0]];
                $links['loser_to_slot'] = $spec['loser_to'][1];
            }
            if ($links) {
                Game::whereKey($ids[$i])->update($links);
            }
        }
    }

    /**
     * Ordre de jeu (et de numérotation) de la phase finale, demande du
     * 2026-11-30 : 1er tour de la Ligue des champions, puis la Ligue des
     * espoirs tour par tour ; un tour suivant des Champions ne passe que
     * juste avant le premier tour Espoirs qui attend ses perdants (la finale
     * Champions arrive donc après la demi-finale Espoirs). Grande finale en
     * dernier. Dans un tour : par position.
     *
     * @param  array<int|string, array{stage: string, round: int, position: int, loser_to: int|string|null}>  $games
     * @return list<int|string> clés de $games dans l'ordre de jeu
     */
    public static function playOrder(array $games): array
    {
        $byRound = [];
        foreach ($games as $key => $game) {
            $byRound[$game['stage']][$game['round']][$game['position']] = $key;
        }
        foreach ($byRound as &$rounds) {
            ksort($rounds);
            foreach ($rounds as &$keys) {
                ksort($keys);
            }
            unset($keys);
        }
        unset($rounds);

        $wbRounds = $byRound[Game::STAGE_WINNER] ?? [];
        $order = [];
        $wbDone = 0;
        $playWbUpTo = function (int $round) use (&$order, &$wbDone, $wbRounds) {
            foreach ($wbRounds as $r => $keys) {
                if ($r > $wbDone && $r <= $round) {
                    array_push($order, ...array_values($keys));
                    $wbDone = $r;
                }
            }
        };

        $playWbUpTo(1);
        foreach ($byRound[Game::STAGE_LOSER] ?? [] as $keys) {
            // Tours Champions dont les perdants descendent dans ce tour Espoirs.
            $needed = 0;
            foreach ($wbRounds as $r => $wbKeys) {
                foreach ($wbKeys as $wbKey) {
                    if (in_array($games[$wbKey]['loser_to'], $keys, true)) {
                        $needed = max($needed, $r);
                    }
                }
            }
            $playWbUpTo($needed);
            array_push($order, ...array_values($keys));
        }
        $playWbUpTo(PHP_INT_MAX);
        foreach ($byRound[Game::STAGE_FINAL] ?? [] as $keys) {
            array_push($order, ...array_values($keys));
        }

        return $order;
    }

    /**
     * Renumérote la phase finale d'un tournoi déjà tiré selon playOrder(),
     * en gardant les mêmes numéros (seul leur ordre change).
     */
    public static function renumber(Tournament $tournament): void
    {
        $games = Game::query()
            ->where('tournament_id', $tournament->id)
            ->where('stage', '!=', Game::STAGE_GROUP)
            ->get()
            ->keyBy('id');
        if ($games->isEmpty()) {
            return;
        }

        $order = self::playOrder($games->map(fn (Game $g) => [
            'stage' => $g->stage,
            'round' => $g->round,
            'position' => $g->position,
            'loser_to' => $g->loser_to_game_id,
        ])->all());
        $numbers = $games->pluck('number')->sort()->values();

        // Deux passes : (tournament_id, number) est unique.
        DB::transaction(function () use ($games, $order, $numbers) {
            foreach ($games as $game) {
                Game::whereKey($game->id)->update(['number' => $game->number + 10000]);
            }
            foreach ($order as $i => $id) {
                Game::whereKey($id)->update(['number' => $numbers[$i]]);
            }
        });
    }
}
