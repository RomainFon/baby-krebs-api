<?php

namespace Tests\Feature;

use App\Models\LeagueGame;
use App\Models\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimulateSeasonTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_simulates_a_coherent_current_season(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'saison');
        file_put_contents($file, json_encode([
            'season' => 'Saison test',
            'months' => 1,
            'players' => [
                ['name' => 'Ana', 'level' => 'fort', 'post' => 'att'],
                ['name' => 'Ben', 'level' => 'fort', 'post' => 'def'],
                ['name' => 'Cléo', 'level' => 'moyen', 'post' => 'att'],
                ['name' => 'Dan', 'level' => 'débutant', 'post' => 'def'],
                ['name' => 'Eva', 'level' => 'débutant', 'post' => 'att'],
                ['name' => 'Fred', 'level' => 'moyen', 'post' => 'def'],
            ],
            'duos' => [['players' => ['Ana', 'Ben'], 'share' => 0.3]],
        ]));

        $this->artisan('baby:simulate-season', ['file' => $file])->assertSuccessful();
        unlink($file);

        $season = Season::query()->where('name', 'Saison test')->firstOrFail();
        $this->assertSame(Season::STATUS_CURRENT, $season->status());
        $games = $season->games;
        $this->assertGreaterThan(30, $games->count());

        foreach ($games as $game) {
            $ids = [$game->a_keeper_id, $game->a_attacker_id, $game->b_keeper_id, $game->b_attacker_id];
            $this->assertCount(4, array_unique($ids));
            $this->assertSame(10, max($game->score_a, $game->score_b));
            $this->assertLessThan(10, min($game->score_a, $game->score_b));
            foreach (['a', 'b'] as $side) {
                if ($game->{"{$side}_keeper_goals"} !== null) {
                    $this->assertSame($game->{"score_{$side}"}, $game->{"{$side}_keeper_goals"} + $game->{"{$side}_attacker_goals"});
                }
            }
        }

        // Démo : les matchs du dernier jour attendent une réponse, un contesté.
        $this->assertSame(1, $games->where('status', LeagueGame::STATUS_DISPUTED)->count());
        $this->assertGreaterThan(0, $games->where('status', LeagueGame::STATUS_PENDING)->count());
        $this->assertFalse($games->firstWhere('status', LeagueGame::STATUS_PENDING)->isCounted());
    }

    public function test_it_refuses_to_overwrite_an_overlapping_season_without_replace(): void
    {
        Season::create(['name' => 'Autre', 'starts_on' => today()->subDays(5), 'ends_on' => today()->addDays(5)]);
        $file = tempnam(sys_get_temp_dir(), 'saison');
        file_put_contents($file, json_encode(['players' => array_map(fn ($n) => ['name' => $n], ['A', 'B', 'C', 'D'])]));

        $this->artisan('baby:simulate-season', ['file' => $file])->assertFailed();
        $this->artisan('baby:simulate-season', ['file' => $file, '--replace' => true])->assertSuccessful();
        unlink($file);
        $this->assertNull(Season::query()->where('name', 'Autre')->first());
    }

    public function test_it_simulates_a_finished_season(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'saison');
        file_put_contents($file, json_encode(['months' => 1, 'players' => array_map(fn ($n) => ['name' => $n], ['A', 'B', 'C', 'D'])]));
        $end = today()->subMonths(2)->toDateString();

        $this->artisan('baby:simulate-season', ['file' => $file, '--end' => $end, '--name' => "Saison d'été"])->assertSuccessful();
        unlink($file);

        $season = Season::query()->where('name', "Saison d'été")->firstOrFail();
        $this->assertSame(Season::STATUS_FINISHED, $season->status());
        $this->assertSame($end, $season->ends_on->toDateString());
        $this->assertGreaterThan(0, $season->games()->count());
        // Tout est validé, et aucun match après la fin.
        $this->assertSame(0, $season->games()->where('status', '!=', LeagueGame::STATUS_CONFIRMED)->count());
        $this->assertSame(0, $season->games()->whereDate('played_on', '>', $end)->count());
    }
}
