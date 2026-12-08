<?php

namespace Database\Seeders;

use App\Models\LeagueGame;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Données de développement : une saison en cours avec une quarantaine de
 * matchs de ligue entre les joueurs existants, dont quelques-uns en attente
 * de confirmation. Des duos réguliers reviennent souvent (stats de duos),
 * les autres matchs mélangent les coéquipiers.
 */
class DemoLeagueSeeder extends Seeder
{
    public function run(): void
    {
        $players = Player::query()->orderBy('id')->pluck('id')->all();
        if (count($players) < 4) {
            return;
        }

        $season = Season::updateOrCreate(
            ['name' => 'Saison d\'hiver'],
            ['starts_on' => today()->subDays(20)->toDateString(), 'ends_on' => today()->addDays(70)->toDateString()],
        );
        $season->games()->delete();
        $admin = User::query()->where('is_admin', true)->first();

        mt_srand(42);
        // Duos réguliers : les 12 premiers joueurs, deux par deux.
        $regulars = array_chunk(array_slice($players, 0, 12), 2);
        $total = 40;
        for ($i = 0; $i < $total; $i++) {
            if (count($regulars) >= 2 && mt_rand(1, 10) <= 7) {
                $pick = array_rand($regulars, 2);
                [$ak, $aa] = mt_rand(0, 1) ? $regulars[$pick[0]] : array_reverse($regulars[$pick[0]]);
                [$bk, $ba] = mt_rand(0, 1) ? $regulars[$pick[1]] : array_reverse($regulars[$pick[1]]);
            } else {
                $four = $players;
                shuffle($four);
                [$ak, $aa, $bk, $ba] = array_slice($four, 0, 4);
            }
            $loser = mt_rand(0, 9);
            $aWins = mt_rand(0, 1) === 1;
            $pending = $i >= $total - 2;
            [$scoreA, $scoreB] = [$aWins ? 10 : $loser, $aWins ? $loser : 10];
            // Buteurs saisis sur la plupart des matchs, gardiens peu prolifiques.
            $split = function (int $points): array {
                $keeper = min($points, mt_rand(0, 3));

                return [$keeper, $points - $keeper];
            };
            [$akg, $aag] = $i % 4 === 3 ? [null, null] : $split($scoreA);
            [$bkg, $bag] = $i % 4 === 3 ? [null, null] : $split($scoreB);
            $season->games()->create([
                'played_on' => today()->subDays(intdiv($total - $i, 2))->toDateString(),
                'a_keeper_id' => $ak,
                'a_attacker_id' => $aa,
                'b_keeper_id' => $bk,
                'b_attacker_id' => $ba,
                'score_a' => $scoreA,
                'score_b' => $scoreB,
                'a_keeper_goals' => $akg,
                'a_attacker_goals' => $aag,
                'b_keeper_goals' => $bkg,
                'b_attacker_goals' => $bag,
                'status' => $pending ? LeagueGame::STATUS_PENDING : LeagueGame::STATUS_CONFIRMED,
                'created_by' => $admin?->id,
                'confirmed_at' => $pending ? null : now(),
            ]);
        }
    }
}
