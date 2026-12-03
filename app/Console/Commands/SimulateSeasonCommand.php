<?php

namespace App\Console\Commands;

use App\Models\LeagueGame;
use App\Models\Player;
use App\Models\Season;
use App\Services\LeagueRatings;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Simule une saison de ligue réaliste à partir d'une liste de joueurs (pour
 * une démo ou une présentation). Développement uniquement.
 *
 * Le fichier JSON (gardé hors des dépôts : il contient de vrais noms) :
 *
 *   {
 *     "season": "Saison 1",
 *     "months": 3,
 *     "games_per_day": [3, 5],
 *     "players": [{"name": "Rémi", "level": "fort", "post": "att"}, ...],
 *     "duos": [{"players": ["Mathieu", "Rémi"], "share": 0.3}]
 *   }
 *
 * level : fort / moyen / debutant ; post : att / def (poste préféré).
 * duos : paires qui jouent souvent ensemble ; share = part des matchs où
 * elles sont alignées ensemble.
 *
 * Usage : php artisan baby:simulate-season chemin/vers/saison.json
 *     ou : php artisan baby:simulate-season - < saison.json (depuis Docker)
 *
 * Par défaut, la saison se termine dans une semaine (donc « en cours »), avec
 * des matchs chaque jour ouvré jusqu'à aujourd'hui. Les derniers matchs
 * restent en attente de confirmation et l'un d'eux est contesté, pour la démo.
 * Avec --end=AAAA-MM-JJ dans le passé, la saison est terminée : tous ses
 * matchs sont validés (pour voir un « Bilan final »). --name remplace le nom
 * du fichier (pour simuler plusieurs saisons avec les mêmes joueurs).
 */
class SimulateSeasonCommand extends Command
{
    protected $signature = 'baby:simulate-season
        {file : Fichier JSON des joueurs (« - » pour lire l\'entrée standard)}
        {--seed=2026 : Graine du hasard (même graine = même saison)}
        {--replace : Supprime les saisons qui chevauchent celle simulée}
        {--end= : Dernier jour de la saison (AAAA-MM-JJ ; défaut : dans 7 jours)}
        {--name= : Nom de la saison (défaut : celui du fichier)}
        {--force : Autorise la commande en production}';

    protected $description = 'Simule une saison de ligue réaliste à partir d\'une liste de joueurs (démo)';

    /** Niveau caché de chaque catégorie (échelle Elo). */
    private const SKILL = ['fort' => 1250, 'moyen' => 1000, 'debutant' => 780];

    /** Malus quand on joue à l'autre poste que son poste préféré. */
    private const OFF_POST = 120;

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Commande de démo : refusée en production (--force pour passer outre).');

            return self::FAILURE;
        }

        $file = $this->argument('file');
        $raw = $file === '-' ? stream_get_contents(STDIN) : @file_get_contents($file);
        $config = $raw ? json_decode($raw, true) : null;
        if (! is_array($config) || empty($config['players']) || count($config['players']) < 4) {
            $this->error('Fichier invalide : il faut au moins 4 joueurs (voir l\'en-tête de la commande).');

            return self::FAILURE;
        }

        mt_srand((int) $this->option('seed'));

        // ---- Joueurs : niveau caché (+ un peu de variété) et activité.
        $roster = [];
        foreach ($config['players'] as $p) {
            $level = $this->normalizeLevel($p['level'] ?? 'moyen');
            $player = Player::findOrCreateByName($p['name']);
            $roster[$player->id] = [
                'player' => $player,
                'skill' => self::SKILL[$level] + mt_rand(-50, 50),
                'post' => str_starts_with(mb_strtolower($p['post'] ?? 'att'), 'd') ? 'keeper' : 'attacker',
                // Certains jouent tous les jours, d'autres de temps en temps.
                'activity' => mt_rand(60, 140) / 100,
            ];
        }
        $byName = collect($roster)->mapWithKeys(fn ($r, $id) => [mb_strtolower($r['player']->name) => $id]);
        $duos = collect($config['duos'] ?? [])->map(fn ($d) => [
            'ids' => array_map(fn ($n) => $byName[mb_strtolower(Player::normalize($n))] ?? null, $d['players'] ?? []),
            'share' => (float) ($d['share'] ?? 0.3),
        ])->filter(fn ($d) => count(array_filter($d['ids'])) === 2)->values();

        // ---- Saison : 3 mois (par défaut), qui se termine dans une semaine.
        $months = (int) ($config['months'] ?? 3);
        $ends = $this->option('end') ? Carbon::parse($this->option('end'))->startOfDay() : today()->addDays(7);
        $starts = $ends->copy()->subMonthsNoOverflow($months)->addDay();
        $name = $this->option('name') ?: ($config['season'] ?? 'Saison simulée');
        // Matchs jusqu'à aujourd'hui, ou jusqu'à la fin d'une saison passée
        // (alors tout est validé : pas de match en attente).
        $lastDay = $ends->lt(today()) ? $ends->copy() : today();
        $finished = $ends->lt(today());

        $overlapping = Season::query()
            ->whereDate('starts_on', '<=', $ends)->whereDate('ends_on', '>=', $starts)
            ->where('name', '!=', $name)->get();
        if ($overlapping->isNotEmpty() && ! $this->option('replace')) {
            $this->error('Saisons qui chevauchent : '.$overlapping->pluck('name')->join(', ').' (--replace pour les supprimer).');

            return self::FAILURE;
        }

        [$minPerDay, $maxPerDay] = $config['games_per_day'] ?? [3, 5];
        $count = 0;

        DB::transaction(function () use ($overlapping, $name, $starts, $ends, $lastDay, $finished, $roster, $duos, $minPerDay, $maxPerDay, &$count) {
            $overlapping->each->delete();
            $season = Season::updateOrCreate(['name' => $name], [
                'starts_on' => $starts->toDateString(),
                'ends_on' => $ends->toDateString(),
                'target_score' => 10,
            ]);
            $season->games()->delete();

            $days = [];
            for ($day = $starts->copy(); $day->lte($lastDay); $day->addDay()) {
                if (! $day->isWeekend()) {
                    $days[] = $day->copy();
                }
            }

            foreach ($days as $index => $day) {
                $isLastDay = ! $finished && $index === count($days) - 1;
                $perDay = mt_rand((int) $minPerDay, (int) $maxPerDay);
                for ($g = 0; $g < $perDay; $g++) {
                    // Non protégé : on fixe nous-mêmes created_at (date de saisie simulée).
                    $data = $this->game($roster, $duos, $day, $isLastDay, $g);
                    LeagueGame::unguarded(fn () => $season->games()->create($data));
                    $count++;
                }
            }
        });

        $this->info("Saison « {$name} » simulée : {$count} matchs du {$starts->format('d/m/Y')} au {$lastDay->format('d/m/Y')}.");
        $this->line($finished
            ? 'Saison terminée : tous les matchs sont validés.'
            : 'Les matchs du dernier jour sont en attente de confirmation (un contesté).');

        return self::SUCCESS;
    }

    /** Un match : 4 joueurs, postes, score cohérent avec les niveaux, buteurs. */
    private function game(array $roster, $duos, Carbon $day, bool $isLastDay, int $index): array
    {
        // Duo habituel aligné ensemble ?
        $teamA = null;
        foreach ($duos as $duo) {
            if (mt_rand(1, 1000) <= $duo['share'] * 1000) {
                $teamA = $duo['ids'];
                break;
            }
        }
        $taken = $teamA ?? [];
        $pick = function () use ($roster, &$taken): int {
            $pool = array_diff(array_keys($roster), $taken);
            $total = array_sum(array_map(fn ($id) => $roster[$id]['activity'], $pool));
            $r = mt_rand() / mt_getrandmax() * $total;
            foreach ($pool as $id) {
                $r -= $roster[$id]['activity'];
                if ($r <= 0) {
                    return $taken[] = $id;
                }
            }

            return $taken[] = end($pool);
        };
        $teamA ??= [$pick(), $pick()];
        $teamB = [$pick(), $pick()];
        if (mt_rand(0, 1)) {
            [$teamA, $teamB] = [$teamB, $teamA];
        }

        $sides = ['a' => $this->posts($roster, $teamA), 'b' => $this->posts($roster, $teamB)];

        // Force du jour : niveau au poste occupé + forme du jour.
        $strength = fn (array $s) => (
            $this->skillAt($roster, $s['keeper'], 'keeper') + $this->skillAt($roster, $s['attacker'], 'attacker')
        ) / 2 + mt_rand(-60, 60);
        $pA = LeagueRatings::expected($strength($sides['a']), $strength($sides['b']));
        $aWins = mt_rand() / mt_getrandmax() < $pA;
        $pWinner = $aWins ? $pA : 1 - $pA;

        // Score du perdant : serré entre équipes proches, plus large sinon,
        // et de temps en temps une fanny quand l'écart est gros.
        if ($pWinner > 0.8 && mt_rand(1, 100) <= 12) {
            $loser = 0;
        } else {
            $closeness = 1 - abs($pWinner - 0.5) * 1.6;
            $loser = max(0, min(9, (int) round(9 * $closeness + mt_rand(-3, 2))));
        }
        [$scoreA, $scoreB] = $aWins ? [10, $loser] : [$loser, 10];

        // Buteurs sur ~85 % des matchs : l'attaquant marque l'essentiel,
        // un peu plus s'il est attaquant de métier.
        $withScorers = mt_rand(1, 100) <= 85;
        $goals = [];
        foreach (['a' => $scoreA, 'b' => $scoreB] as $slot => $points) {
            $attacker = $sides[$slot]['attacker'];
            $share = $roster[$attacker]['post'] === 'attacker' ? 0.8 : 0.65;
            $byAttacker = 0;
            for ($i = 0; $i < $points; $i++) {
                $byAttacker += (int) (mt_rand() / mt_getrandmax() < $share);
            }
            $goals["{$slot}_attacker_goals"] = $withScorers ? $byAttacker : null;
            $goals["{$slot}_keeper_goals"] = $withScorers ? $points - $byAttacker : null;
        }

        // Dernier jour : en attente de confirmation, le premier contesté.
        $status = ! $isLastDay ? LeagueGame::STATUS_CONFIRMED
            : ($index === 0 ? LeagueGame::STATUS_DISPUTED : LeagueGame::STATUS_PENDING);
        $createdAt = $isLastDay ? now()->subHours(3 - min($index, 2)) : $day->copy()->setTime(12 + $index, mt_rand(0, 59));

        return [
            'played_on' => $day->toDateString(),
            'a_keeper_id' => $sides['a']['keeper'],
            'a_attacker_id' => $sides['a']['attacker'],
            'b_keeper_id' => $sides['b']['keeper'],
            'b_attacker_id' => $sides['b']['attacker'],
            'score_a' => $scoreA,
            'score_b' => $scoreB,
            'status' => $status,
            'confirmed_at' => $status === LeagueGame::STATUS_CONFIRMED ? $createdAt : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ] + $goals;
    }

    /** Postes d'un duo : chacun à son poste préféré, au hasard si les deux veulent le même. */
    private function posts(array $roster, array $pair): array
    {
        [$x, $y] = $pair;
        if ($roster[$x]['post'] === $roster[$y]['post']) {
            [$x, $y] = mt_rand(0, 1) ? [$x, $y] : [$y, $x];

            return ['keeper' => $x, 'attacker' => $y];
        }

        return $roster[$x]['post'] === 'keeper' ? ['keeper' => $x, 'attacker' => $y] : ['keeper' => $y, 'attacker' => $x];
    }

    private function skillAt(array $roster, int $id, string $post): int
    {
        return $roster[$id]['skill'] - ($roster[$id]['post'] === $post ? 0 : self::OFF_POST);
    }

    private function normalizeLevel(string $level): string
    {
        $level = strtr(mb_strtolower(trim($level)), ['é' => 'e', 'è' => 'e']);

        return array_key_exists($level, self::SKILL) ? $level : 'moyen';
    }
}
