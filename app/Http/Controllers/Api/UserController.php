<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Player;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    // Comptes créés par l'admin (liste blanche de la connexion Microsoft) :
    // un email et, pour un joueur, le joueur rattaché (existant ou nouveau).
    public function store(Request $request): UserResource
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'is_admin' => ['sometimes', 'boolean'],
            'player_id' => ['nullable', 'integer', 'exists:players,id', Rule::unique('users', 'player_id')],
            'player_name' => ['nullable', 'string', 'max:50'],
        ], [
            'email.unique' => 'Un compte existe déjà avec cet email.',
            'player_id.unique' => 'Ce joueur est déjà rattaché à un autre compte.',
        ]);
        $isAdmin = (bool) ($data['is_admin'] ?? false);

        $player = null;
        if (! empty($data['player_id'])) {
            $player = Player::findOrFail($data['player_id']);
        } elseif (! empty($data['player_name'])) {
            if ($existing = Player::findByName($data['player_name'])) {
                throw ValidationException::withMessages(['player_name' => "Le joueur {$existing->name} existe déjà : choisis-le dans la liste."]);
            }
            $player = Player::create(['name' => Player::normalize($data['player_name'])]);
        } elseif (! $isAdmin) {
            throw ValidationException::withMessages(['player_id' => 'Choisis le joueur de ce compte (ou crée-le).']);
        }

        $user = User::create([
            'name' => $player?->name ?? Str::before($data['email'], '@'),
            'email' => $data['email'],
            'is_admin' => $isAdmin,
            'player_id' => $player?->id,
        ]);

        return new UserResource($user->fresh('player'));
    }

    public function index(): AnonymousResourceCollection
    {
        return UserResource::collection(User::query()->with('player')->orderBy('name')->get());
    }

    public function update(Request $request, User $user): UserResource
    {
        $data = $request->validate([
            'player_id' => ['sometimes', 'nullable', 'integer', 'exists:players,id', Rule::unique('users', 'player_id')->ignore($user->id)],
            'is_admin' => ['sometimes', 'boolean'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ], [
            'player_id.unique' => 'Ce joueur est déjà rattaché à un autre compte.',
            'email.unique' => 'Un compte existe déjà avec cet email.',
        ]);
        if (isset($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }

        if (array_key_exists('is_admin', $data) && ! $data['is_admin'] && $user->is($request->user())) {
            throw ValidationException::withMessages(['is_admin' => 'Tu ne peux pas te retirer toi-même les droits admin.']);
        }

        $user->update($data);

        return new UserResource($user->fresh('player'));
    }

    public function destroy(Request $request, User $user): Response
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'Tu ne peux pas supprimer ton propre compte.']);
        }
        // Le joueur et son historique restent : seul l'accès est supprimé.
        $user->delete();

        return response()->noContent();
    }
}
