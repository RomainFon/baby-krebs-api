<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LeagueGameRequest;
use App\Http\Resources\SeasonDetailResource;
use App\Models\LeagueGame;
use App\Models\Season;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Matchs de ligue. Un joueur saisit un match auquel il a participé (en
 * attente), un adversaire le confirme ou le conteste ; un admin saisit,
 * corrige, tranche ou supprime n'importe quel match. Saisie publique : sans
 * compte (ou par un compte hors du match), le match est anonyme et attend
 * qu'un des 4 joueurs le confirme, sans validation au bout de 48 h.
 */
class LeagueGameController extends Controller
{
    public function store(LeagueGameRequest $request, Season $season): SeasonDetailResource
    {
        // Route publique : compte connecté s'il y en a un (session Sanctum),
        // lu comme le ferait le middleware auth:sanctum.
        Auth::shouldUse('sanctum');
        /** @var User|null $user */
        $user = $request->user();
        $isAdmin = (bool) $user?->is_admin;
        $data = $request->validated();

        if (! $isAdmin && $season->status() !== Season::STATUS_CURRENT) {
            throw ValidationException::withMessages(['played_on' => 'Cette saison n\'est pas en cours.']);
        }
        $ids = array_map(fn ($f) => (int) $data[$f], LeagueGameRequest::PLAYER_FIELDS);
        $plays = $user?->player_id && in_array($user->player_id, $ids, true);

        $season->games()->create($data + [
            'created_by' => $user?->id,
            // Ni admin ni joueur du match : il faudra qu'un des 4 confirme.
            'anonymous' => ! $isAdmin && ! $plays,
            // Saisi par un admin : confirmé d'office.
            'status' => $isAdmin ? LeagueGame::STATUS_CONFIRMED : LeagueGame::STATUS_PENDING,
            'confirmed_by' => $isAdmin ? $user->id : null,
            'confirmed_at' => $isAdmin ? now() : null,
        ]);

        return new SeasonDetailResource($season);
    }

    public function confirm(Request $request, LeagueGame $leagueGame): SeasonDetailResource
    {
        $this->ensureCanAnswer($request->user(), $leagueGame);
        $leagueGame->update([
            'status' => LeagueGame::STATUS_CONFIRMED,
            'confirmed_by' => $request->user()->id,
            'confirmed_at' => now(),
        ]);

        return new SeasonDetailResource($leagueGame->season);
    }

    public function dispute(Request $request, LeagueGame $leagueGame): SeasonDetailResource
    {
        $this->ensureCanAnswer($request->user(), $leagueGame);
        $leagueGame->update(['status' => LeagueGame::STATUS_DISPUTED, 'confirmed_by' => null, 'confirmed_at' => null]);

        return new SeasonDetailResource($leagueGame->season);
    }

    // Admin : corriger le match et/ou trancher son statut.
    public function update(LeagueGameRequest $request, LeagueGame $leagueGame): SeasonDetailResource
    {
        $status = $request->validate([
            'status' => ['sometimes', Rule::in([LeagueGame::STATUS_PENDING, LeagueGame::STATUS_CONFIRMED, LeagueGame::STATUS_DISPUTED])],
        ])['status'] ?? $leagueGame->status;

        $leagueGame->update($request->validated() + [
            'status' => $status,
            'confirmed_by' => $status === LeagueGame::STATUS_CONFIRMED ? $request->user()->id : null,
            'confirmed_at' => $status === LeagueGame::STATUS_CONFIRMED ? now() : null,
        ]);

        return new SeasonDetailResource($leagueGame->season);
    }

    // Admin, ou celui qui l'a saisi tant qu'il n'est pas confirmé (faute de frappe).
    public function destroy(Request $request, LeagueGame $leagueGame): SeasonDetailResource
    {
        /** @var User $user */
        $user = $request->user();
        $ownPending = ! $leagueGame->anonymous && $leagueGame->created_by === $user->id && ! $leagueGame->isCounted();
        abort_unless($user->is_admin || $ownPending, 403, 'Seul un admin peut supprimer ce match.');

        $season = $leagueGame->season;
        $leagueGame->delete();

        return new SeasonDetailResource($season);
    }

    /**
     * Confirmer / contester : un joueur du côté adverse à celui qui a saisi,
     * tant que le match est en attente. Saisie anonyme : n'importe lequel des 4.
     */
    private function ensureCanAnswer(User $user, LeagueGame $game): void
    {
        if ($game->status !== LeagueGame::STATUS_PENDING || $game->isCounted()) {
            throw ValidationException::withMessages(['status' => 'Ce match a déjà été traité.']);
        }
        $side = $game->sideOf($user->player_id);
        $creatorSide = $game->creatorSide();
        abort_unless($side !== null && $side !== $creatorSide, 403, 'Seul un adversaire de celui qui a saisi le match peut répondre.');
    }
}
