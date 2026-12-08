<?php

namespace Tests\Feature;

use App\Models\LeagueGame;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use App\Services\LeagueRatings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class LeagueTest extends TestCase
{
    use RefreshDatabase;

    private Season $season;

    /** @var array<string, Player> */
    private array $p = [];

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
        $this->season = Season::create(['name' => 'Hiver', 'starts_on' => '2026-12-01', 'ends_on' => '2027-02-28']);
        foreach (['romain', 'lea', 'hugo', 'zoe', 'max'] as $name) {
            $this->p[$name] = Player::create(['name' => ucfirst($name)]);
            $this->u[$name] = User::factory()->player($this->p[$name]->id)->create();
        }
    }

    /** Romain (gardien) + Léa contre Hugo (gardien) + Zoé. */
    private function payload(array $override = []): array
    {
        return $override + [
            'played_on' => '2026-12-09',
            'a_keeper_id' => $this->p['romain']->id,
            'a_attacker_id' => $this->p['lea']->id,
            'b_keeper_id' => $this->p['hugo']->id,
            'b_attacker_id' => $this->p['zoe']->id,
            'score_a' => 10,
            'score_b' => 9,
        ];
    }

    private function enter(string $who, array $override = []): LeagueGame
    {
        $this->actingAs($this->u[$who])
            ->postJson("/api/seasons/{$this->season->id}/games", $this->payload($override))
            ->assertSuccessful();

        return LeagueGame::query()->latest('id')->first();
    }

    private function ranking(): array
    {
        return collect($this->getJson("/api/seasons/{$this->season->id}")->assertOk()->json('data.ranking'))
            ->keyBy('player.name')->all();
    }

    public function test_elo_formula(): void
    {
        $this->assertEqualsWithDelta(0.5, LeagueRatings::expected(1000, 1000), 1e-9);
        $this->assertEqualsWithDelta(1 / 11, LeagueRatings::expected(1000, 1400), 1e-9);
        $this->assertSame(1.0, LeagueRatings::margin(1, 10));
        $this->assertSame(2.0, LeagueRatings::margin(-10, 10));
        $this->assertSame(LeagueRatings::PROVISIONAL_K, LeagueRatings::kFactor(0));
        $this->assertSame(LeagueRatings::K, LeagueRatings::kFactor(LeagueRatings::PROVISIONAL_GAMES));
    }

    public function test_a_game_counts_once_an_opponent_confirms_it(): void
    {
        $game = $this->enter('romain');
        $this->assertSame(LeagueGame::STATUS_PENDING, $game->status);
        $this->assertSame([], $this->ranking(), 'En attente : ne compte pas encore');

        // Ni son coéquipier ni un joueur extérieur ne peuvent confirmer.
        $this->actingAs($this->u['lea'])->postJson("/api/league-games/{$game->id}/confirm")->assertForbidden();
        $this->actingAs($this->u['max'])->postJson("/api/league-games/{$game->id}/confirm")->assertForbidden();

        $this->actingAs($this->u['zoe'])->postJson("/api/league-games/{$game->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.games.0.counted', true)
            ->assertJsonPath("data.games.0.deltas.{$this->p['romain']->id}", 20);

        // 10-9 entre débutants à égalité : 40 × 1 × 0,5 = ±20.
        $ranking = $this->ranking();
        $this->assertSame(1020, $ranking['Romain']['elo']);
        $this->assertSame(1020, $ranking['Lea']['elo']);
        $this->assertSame(980, $ranking['Hugo']['elo']);
        $this->assertSame(1, $ranking['Romain']['keeper']['games']);
        $this->assertSame(1, $ranking['Lea']['attacker']['wins']);
        $this->assertFalse($ranking['Romain']['ranked'], 'En placement avant 5 matchs');
    }

    public function test_a_fanny_is_worth_twice_a_close_win(): void
    {
        $game = $this->enter('romain', ['score_a' => 0, 'score_b' => 10]);
        $this->actingAs($this->u['hugo'])->postJson("/api/league-games/{$game->id}/confirm")->assertOk();

        $ranking = $this->ranking();
        $this->assertSame(1040, $ranking['Hugo']['elo']);
        $this->assertSame(960, $ranking['Romain']['elo']);
    }

    public function test_a_disputed_game_does_not_count(): void
    {
        $game = $this->enter('romain');
        $this->actingAs($this->u['hugo'])->postJson("/api/league-games/{$game->id}/dispute")
            ->assertOk()
            ->assertJsonPath('data.games.0.status', LeagueGame::STATUS_DISPUTED);
        $this->assertSame([], $this->ranking());

        // Déjà traité : plus de réponse possible.
        $this->actingAs($this->u['zoe'])->postJson("/api/league-games/{$game->id}/confirm")->assertUnprocessable();

        // L'admin tranche.
        $admin = User::factory()->create();
        $this->actingAs($admin)->patchJson("/api/league-games/{$game->id}", $this->payload(['status' => 'confirmed']))->assertOk();
        $this->assertSame(1020, $this->ranking()['Romain']['elo']);
    }

    public function test_a_pending_game_counts_after_48_hours(): void
    {
        $game = $this->enter('romain');
        $this->travel(47)->hours();
        $this->assertSame([], $this->ranking());

        $this->travel(2)->hours();
        $this->assertSame(1020, $this->ranking()['Romain']['elo']);
        // Trop tard pour contester.
        $this->actingAs($this->u['hugo'])->postJson("/api/league-games/{$game->id}/dispute")->assertUnprocessable();
    }

    public function test_entry_rules(): void
    {
        $url = "/api/seasons/{$this->season->id}/games";

        // 4 joueurs différents, score valide, date dans la saison et pas future.
        $this->actingAs($this->u['romain'])->postJson($url, $this->payload(['b_keeper_id' => $this->p['lea']->id]))->assertUnprocessable();
        $this->actingAs($this->u['romain'])->postJson($url, $this->payload(['score_a' => 11]))->assertUnprocessable();
        $this->actingAs($this->u['romain'])->postJson($url, $this->payload(['score_a' => 8]))->assertUnprocessable();
        $this->actingAs($this->u['romain'])->postJson($url, $this->payload(['played_on' => '2026-12-11']))->assertUnprocessable();
        $this->actingAs($this->u['romain'])->postJson($url, $this->payload(['played_on' => '2026-11-30']))->assertUnprocessable();
        // Visiteur : mêmes règles.
        auth()->forgetGuards();
        $this->postJson($url, $this->payload(['score_a' => 8]))->assertUnprocessable();
    }

    public function test_anyone_can_enter_a_game_but_it_never_auto_confirms(): void
    {
        $url = "/api/seasons/{$this->season->id}/games";

        // Visiteur sans compte : enregistré, en attente, anonyme, sans échéance.
        $this->postJson($url, $this->payload())
            ->assertSuccessful()
            ->assertJsonPath('data.games.0.status', LeagueGame::STATUS_PENDING)
            ->assertJsonPath('data.games.0.anonymous', true)
            ->assertJsonPath('data.games.0.auto_confirm_at', null)
            ->assertJsonPath('data.games.0.created_side', null);
        $anonymous = LeagueGame::query()->latest('id')->first();
        $this->assertNull($anonymous->created_by);

        // Compte connecté qui n'a pas joué : saisie anonyme aussi.
        $this->actingAs($this->u['max'])->postJson($url, $this->payload())->assertSuccessful();
        $byOutsider = LeagueGame::query()->latest('id')->first();
        $this->assertTrue($byOutsider->anonymous);
        // Joueur du match : saisie classique.
        $this->assertFalse($this->enter('romain')->anonymous);

        // Jamais validé tout seul, même longtemps après.
        $this->travel(30)->days();
        $this->assertFalse($anonymous->fresh()->isCounted());
        $ranking = $this->ranking();
        $this->assertSame(1, $ranking['Romain']['games'], 'Seule la saisie classique compte au bout de 48 h');

        // N'importe lequel des 4 joueurs peut répondre, même du côté « gagnant ».
        $this->actingAs($this->u['max'])->postJson("/api/league-games/{$anonymous->id}/confirm")->assertForbidden();
        $this->actingAs($this->u['lea'])->postJson("/api/league-games/{$anonymous->id}/confirm")
            ->assertOk();
        $this->assertSame(2, $this->ranking()['Romain']['games']);
        $this->actingAs($this->u['hugo'])->postJson("/api/league-games/{$byOutsider->id}/dispute")->assertOk();

        // Personne ne peut supprimer une saisie anonyme, sauf un admin.
        $this->actingAs($this->u['max'])->deleteJson("/api/league-games/{$byOutsider->id}")->assertForbidden();
        $this->actingAs(User::factory()->create())->deleteJson("/api/league-games/{$byOutsider->id}")->assertOk();
    }

    public function test_scorers_are_optional_per_side_and_must_match_the_score(): void
    {
        $url = "/api/seasons/{$this->season->id}/games";
        $as = fn () => $this->actingAs($this->u['romain']);

        // Un seul des deux joueurs, ou un total faux : refusé.
        $as()->postJson($url, $this->payload(['a_keeper_goals' => 3]))
            ->assertUnprocessable()->assertJsonValidationErrors('a_keeper_goals');
        $as()->postJson($url, $this->payload(['a_keeper_goals' => 3, 'a_attacker_goals' => 6]))
            ->assertUnprocessable()->assertJsonValidationErrors('a_keeper_goals');

        // Côté A saisi (3 + 7 = 10), côté B non saisi : accepté.
        $game = $this->enter('romain', ['a_keeper_goals' => 3, 'a_attacker_goals' => 7]);
        $this->actingAs($this->u['hugo'])->postJson("/api/league-games/{$game->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.games.0.a_attacker_goals', 7)
            ->assertJsonPath('data.games.0.b_keeper_goals', null);

        $ranking = $this->ranking();
        $this->assertSame(3, $ranking['Romain']['goals']);
        $this->assertSame(3, $ranking['Romain']['goals_as_keeper']);
        $this->assertSame(7, $ranking['Lea']['goals_as_attacker']);
        $this->assertSame(1, $ranking['Lea']['games_with_goals']);
        $this->assertSame(0, $ranking['Hugo']['games_with_goals'], 'Côté B sans buteurs');
    }

    public function test_the_creator_can_delete_a_pending_game_but_not_others(): void
    {
        $game = $this->enter('romain');
        $this->actingAs($this->u['hugo'])->deleteJson("/api/league-games/{$game->id}")->assertForbidden();
        $this->actingAs($this->u['romain'])->deleteJson("/api/league-games/{$game->id}")->assertOk();
        $this->assertModelMissing($game);
    }

    public function test_a_game_entered_by_an_admin_is_confirmed(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->postJson("/api/seasons/{$this->season->id}/games", $this->payload())->assertSuccessful();
        $this->assertSame(1020, $this->ranking()['Romain']['elo']);
    }

    public function test_duo_elo_starts_at_1000_and_faces_individual_elo(): void
    {
        $admin = User::factory()->create();
        $post = fn (array $override = []) => $this->actingAs($admin)
            ->postJson("/api/seasons/{$this->season->id}/games", $this->payload($override))
            ->assertSuccessful();

        // 1) Romain + Léa battent Hugo + Zoé 10-9, tout le monde à 1000 : ±20.
        $post();
        // 2) Romain + Max (nouveau duo, à 1000 même si Romain est à 1020)
        //    battent Hugo + Zoé (980 chacun en individuel) 10-9.
        $post(['a_attacker_id' => $this->p['max']->id]);

        $duos = collect($this->getJson("/api/seasons/{$this->season->id}")->assertOk()->json('data.duos'))
            ->keyBy(fn ($d) => $d['players'][0]['name'].'+'.$d['players'][1]['name']);

        $this->assertCount(3, $duos);
        // Le poste ne compte pas : un seul duo Romain + Léa.
        $this->assertSame(1020, $duos['Romain+Lea']['elo']);
        $this->assertSame(1, $duos['Romain+Lea']['games']);
        // 40 × (1 − attendu(1000 contre 980)) ≈ +19.
        $this->assertSame(1019, $duos['Romain+Max']['elo']);
        $this->assertSame(19, $duos['Romain+Max']['last_delta']);
        // Hugo + Zoé : −20, puis 40 × (0 − attendu(980 contre 1010)) ≈ −18.
        $this->assertSame(962, $duos['Hugo+Zoe']['elo']);
        $this->assertSame(2, $duos['Hugo+Zoe']['losses']);
        $this->assertSame(18, $duos['Hugo+Zoe']['goals_for']);

        // Synergie = Elo du duo − moyenne de l'Elo de ses 2 joueurs
        // (Romain ≈ 1038, Max ≈ 1018) : ≈ −9.
        $this->assertSame(-9, $duos['Romain+Max']['synergy']);
        $this->assertFalse($duos['Romain+Max']['ranked'], 'Classé à partir de 5 matchs ensemble');
    }

    public function test_players_cannot_log_in_with_a_password(): void
    {
        // Requête « SPA » (Referer connu) : Sanctum démarre la session.
        $this->withHeader('Referer', config('app.frontend_url'));
        $player = User::factory()->create(['is_admin' => false, 'password' => 'password']);
        $this->postJson('/api/login', ['email' => $player->email, 'password' => 'password'])->assertUnprocessable();
        $this->assertGuest();

        $admin = User::factory()->create(['password' => 'password']);
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'password'])->assertNoContent();
    }

    public function test_players_cannot_use_admin_routes(): void
    {
        $this->actingAs($this->u['romain'])->postJson('/api/tournaments', ['name' => 'X'])->assertForbidden();
        $this->actingAs($this->u['romain'])->postJson('/api/seasons', ['name' => 'X', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-31'])->assertForbidden();
        $this->actingAs($this->u['romain'])->getJson('/api/users')->assertForbidden();
    }

    public function test_seasons_cannot_overlap(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->postJson('/api/seasons', ['name' => 'Printemps', 'starts_on' => '2027-02-15', 'ends_on' => '2027-05-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->actingAs($admin)->postJson('/api/seasons', ['name' => 'Printemps', 'starts_on' => '2027-03-01', 'ends_on' => '2027-05-31'])
            ->assertSuccessful()->assertJsonPath('data.status', Season::STATUS_UPCOMING);
    }

    public function test_admin_creates_and_deletes_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $free = Player::create(['name' => 'Nina']);

        // Un compte joueur doit avoir son joueur, libre.
        $this->actingAs($admin)->postJson('/api/users', ['email' => 'nina@entreprise.fr'])
            ->assertUnprocessable()->assertJsonValidationErrors('player_id');
        $this->actingAs($admin)->postJson('/api/users', ['email' => 'x@entreprise.fr', 'player_id' => $this->p['romain']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('player_id');

        $this->actingAs($admin)->postJson('/api/users', ['email' => ' Nina@Entreprise.fr ', 'player_id' => $free->id])
            ->assertSuccessful()->assertJsonPath('data.email', 'nina@entreprise.fr')
            ->assertJsonPath('data.player.name', 'Nina')->assertJsonPath('data.is_admin', false);
        $this->actingAs($admin)->postJson('/api/users', ['email' => 'nina@entreprise.fr', 'player_name' => 'Autre'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        // Nouveau joueur créé avec le compte ; nom déjà pris refusé.
        $this->actingAs($admin)->postJson('/api/users', ['email' => 'zz@entreprise.fr', 'player_name' => 'nina'])
            ->assertUnprocessable()->assertJsonValidationErrors('player_name');
        $this->actingAs($admin)->postJson('/api/users', ['email' => 'paul@entreprise.fr', 'player_name' => 'Paul'])
            ->assertSuccessful()->assertJsonPath('data.player.name', 'Paul');

        // Admin sans joueur possible.
        $this->actingAs($admin)->postJson('/api/users', ['email' => 'boss@entreprise.fr', 'is_admin' => true])
            ->assertSuccessful()->assertJsonPath('data.player', null);

        // Les joueurs ne gèrent pas les comptes ; suppression : l'accès, pas le joueur.
        $this->actingAs($this->u['lea'])->postJson('/api/users', ['email' => 'a@b.fr', 'player_name' => 'A'])->assertForbidden();
        $nina = User::query()->where('email', 'nina@entreprise.fr')->firstOrFail();
        $this->actingAs($admin)->deleteJson("/api/users/{$nina->id}")->assertNoContent();
        $this->assertModelExists($free);
        $this->actingAs($admin)->deleteJson("/api/users/{$admin->id}")->assertUnprocessable();
    }

    private function fakeMicrosoftUser(string $id, string $email, string $name): void
    {
        $user = (new SocialiteUser)->setRaw(['mail' => $email, 'userPrincipalName' => $email])
            ->map(['id' => $id, 'email' => $email, 'name' => $name]);
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('microsoft')->andReturn($provider);
    }

    public function test_sso_only_lets_in_accounts_created_by_an_admin(): void
    {
        config(['services.microsoft.tenant' => '0a1b2c3d-0000-4000-8000-000000000000']);
        $this->fakeMicrosoftUser('ms-nina', 'nina@entreprise.fr', 'Nina Martin');

        // Inconnu : refusé, même avec le tenant de l'entreprise, et aucun compte créé.
        $this->get('/api/auth/microsoft/callback')->assertRedirect(config('app.frontend_url').'/login?error=unauthorized');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'nina@entreprise.fr']);

        $player = Player::create(['name' => 'Nina']);
        $user = User::factory()->player($player->id)->create(['email' => 'nina@entreprise.fr']);
        $this->get('/api/auth/microsoft/callback')->assertRedirect(config('app.frontend_url').'/ligue');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('ms-nina', $user->fresh()->microsoft_id);
    }

    public function test_home_stats_include_counted_league_games(): void
    {
        // Admin : confirmé d'office. Le match en attente, lui, ne compte pas.
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->postJson("/api/seasons/{$this->season->id}/games", $this->payload([
            'score_a' => 10, 'score_b' => 0,
            'a_keeper_goals' => 2, 'a_attacker_goals' => 8,
        ]))->assertSuccessful();
        $this->enter('romain');

        $stats = $this->getJson('/api/stats')->assertOk()->json('data');
        $this->assertSame(1, $stats['games_played']);
        $this->assertSame(1, $stats['most_games']['stats']['played']);
        $this->assertContains($stats['fanny_victim']['name'], ['Hugo', 'Zoe']);
        $this->assertSame('Lea', $stats['top_scorer']['name']);
        $this->assertSame(8, $stats['top_scorer']['stats']['goals_scored']);
        $this->assertSame(1, $stats['best_keeper']['stats']['games_as_keeper']);
    }

    public function test_player_page_merges_league_games_and_seasons(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        foreach (range(1, LeagueRatings::MIN_GAMES) as $_) {
            $this->actingAs($admin)->postJson("/api/seasons/{$this->season->id}/games", $this->payload([
                'a_keeper_goals' => 1, 'a_attacker_goals' => 9,
            ]))->assertSuccessful();
        }

        $data = $this->getJson("/api/players/{$this->p['lea']->id}")->assertOk()->json('data');
        $this->assertSame(LeagueRatings::MIN_GAMES, $data['stats']['played']);
        $this->assertSame(LeagueRatings::MIN_GAMES, $data['stats']['games_as_attacker']);
        $this->assertSame(9 * LeagueRatings::MIN_GAMES, $data['stats']['goals_scored']);
        $this->assertCount(LeagueRatings::MIN_GAMES, $data['games']);
        $this->assertSame('league', $data['games'][0]['kind']);
        $this->assertSame('Hugo & Zoe', $data['games'][0]['opponent_name']);
        $this->assertSame('Romain', $data['partners'][0]['name']);
        $this->assertSame(LeagueRatings::MIN_GAMES, $data['partners'][0]['wins']);
        $this->assertSame('Hiver', $data['league_seasons'][0]['name']);
        $this->assertContains($data['league_seasons'][0]['rank'], [1, 2]);
        // Courbe : un point par match, qui finit sur l'Elo du classement.
        $season = $data['league_seasons'][0];
        $this->assertCount(LeagueRatings::MIN_GAMES, $season['history']);
        $this->assertSame($season['elo'], end($season['history'])['elo']);
        $this->assertSame(max(array_column($season['history'], 'elo')), $season['peak']);

        $list = collect($this->getJson('/api/players')->json('data'))->keyBy('name');
        $this->assertSame(LeagueRatings::MIN_GAMES, $list['Lea']['stats']['wins']);
    }
}
