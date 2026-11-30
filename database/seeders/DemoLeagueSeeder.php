<?php

namespace Database\Seeders;

use App\Models\LeagueGame;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Données de développement : une saison en cours avec une vingtaine de
 * matchs de ligue entre les joueurs existants (coéquipiers mélangés), dont
 * quelques-uns en attente de confirmation.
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
        for ($i = 0; $i < 22; $i++) {
            $four = $players;
            shuffle($four);
            [$ak, $aa, $bk, $ba] = array_slice($four, 0, 4);
            $loser = mt_rand(0, 9);
            $aWins = mt_rand(0, 1) === 1;
            $pending = $i >= 20;
            $season->games()->create([
                'played_on' => today()->subDays(max(0, 20 - $i))->toDateString(),
                'a_keeper_id' => $ak,
                'a_attacker_id' => $aa,
                'b_keeper_id' => $bk,
                'b_attacker_id' => $ba,
                'score_a' => $aWins ? 10 : $loser,
                'score_b' => $aWins ? $loser : 10,
                'status' => $pending ? LeagueGame::STATUS_PENDING : LeagueGame::STATUS_CONFIRMED,
                'created_by' => $admin?->id,
                'confirmed_at' => $pending ? null : now(),
            ]);
        }
    }
}
