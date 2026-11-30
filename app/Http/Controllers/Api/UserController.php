<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Player;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /** Joueurs pas encore rattachés à un compte (liste du « Je suis… »). */
    public function availablePlayers(): JsonResponse
    {
        return response()->json([
            'data' => Player::query()
                ->whereNotIn('id', User::query()->whereNotNull('player_id')->select('player_id'))
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    /**
     * « Je suis… » : rattache le compte connecté à un joueur libre, ou crée
     * son joueur. Une seule fois : ensuite seul un admin peut changer le lien.
     */
    public function claimPlayer(Request $request): UserResource
    {
        $user = $request->user();
        if ($user->player_id) {
            throw ValidationException::withMessages(['player_id' => 'Ton compte est déjà rattaché à un joueur : demande à un admin pour changer.']);
        }

        $data = $request->validate([
            'player_id' => ['required_without:name', 'nullable', 'integer', 'exists:players,id', Rule::unique('users', 'player_id')],
            'name' => ['required_without:player_id', 'nullable', 'string', 'max:50'],
        ], [
            'player_id.unique' => 'Ce joueur est déjà rattaché à un autre compte.',
        ]);

        if (! empty($data['player_id'])) {
            $player = Player::findOrFail($data['player_id']);
        } else {
            if ($existing = Player::findByName($data['name'])) {
                throw ValidationException::withMessages(['name' => "Le joueur {$existing->name} existe déjà : choisis-le dans la liste."]);
            }
            $player = Player::create(['name' => Player::normalize($data['name'])]);
        }

        $user->update(['player_id' => $player->id]);

        return new UserResource($user->fresh('player'));
    }

    // ---- Admin

    public function index(): AnonymousResourceCollection
    {
        return UserResource::collection(User::query()->with('player')->orderBy('name')->get());
    }

    public function update(Request $request, User $user): UserResource
    {
        $data = $request->validate([
            'player_id' => ['sometimes', 'nullable', 'integer', 'exists:players,id', Rule::unique('users', 'player_id')->ignore($user->id)],
            'is_admin' => ['sometimes', 'boolean'],
        ], [
            'player_id.unique' => 'Ce joueur est déjà rattaché à un autre compte.',
        ]);

        if (array_key_exists('is_admin', $data) && ! $data['is_admin'] && $user->is($request->user())) {
            throw ValidationException::withMessages(['is_admin' => 'Tu ne peux pas te retirer toi-même les droits admin.']);
        }

        $user->update($data);

        return new UserResource($user->fresh('player'));
    }
}
