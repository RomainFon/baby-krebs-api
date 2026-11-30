<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;

// Déclaré dans routes/web.php (pas api.php) : voir le commentaire sur ces
// routes.
//
// Depuis les ligues (2026-11-30), toute l'entreprise se connecte : un compte
// Microsoft inconnu devient un compte joueur. Uniquement si le SSO est limité
// à l'annuaire de l'entreprise (MICROSOFT_TENANT_ID = ID de l'annuaire) :
// avec un tenant générique (`common`, `organizations`, `consumers`), n'importe
// quel compte Microsoft pourrait s'authentifier, on retombe donc sur la liste
// blanche (comptes déjà existants seulement).
class MicrosoftAuthController extends Controller
{
    private const GENERIC_TENANTS = ['common', 'organizations', 'consumers'];

    public function redirect(): RedirectResponse
    {
        return Socialite::driver('microsoft')->redirect();
    }

    public function callback(): RedirectResponse
    {
        $front = config('app.frontend_url');
        $login = $front.'/login';

        try {
            $microsoftUser = Socialite::driver('microsoft')->user();
        } catch (\Throwable $e) {
            report($e);

            return redirect($login.'?error=microsoft');
        }

        // Microsoft expose l'adresse dans `mail` (comptes pro, souvent) et/ou
        // `userPrincipalName` (identifiant de connexion, = email pour les
        // comptes personnels) : on accepte l'un ou l'autre.
        $emails = collect([$microsoftUser->getEmail(), $microsoftUser->getRaw()['mail'] ?? null])
            ->filter()
            ->map(fn (string $email) => mb_strtolower(trim($email)))
            ->unique()
            ->values();

        $user = User::query()->where('microsoft_id', $microsoftUser->getId())->first()
            ?? User::query()->whereIn(DB::raw('lower(email)'), $emails)->first();

        if (! $user) {
            if (! self::opensAccounts() || $emails->isEmpty()) {
                return redirect($login.'?error=unauthorized');
            }
            $user = User::create([
                'name' => $microsoftUser->getName() ?: $emails->first(),
                'email' => $emails->first(),
                'is_admin' => false,
                'player_id' => self::unclaimedPlayerNamed($microsoftUser->getName())?->id,
            ]);
        }

        if ($user->microsoft_id !== $microsoftUser->getId()) {
            $user->update(['microsoft_id' => $microsoftUser->getId()]);
        }

        Auth::login($user, remember: true);
        request()->session()->regenerate();

        return redirect($front.($user->is_admin ? '/admin' : '/ligue'));
    }

    /** Création de comptes joueurs : seulement avec le tenant de l'entreprise. */
    public static function opensAccounts(): bool
    {
        $tenant = mb_strtolower((string) config('services.microsoft.tenant'));

        return $tenant !== '' && ! in_array($tenant, self::GENERIC_TENANTS, true);
    }

    // Rattachement automatique si un joueur porte exactement le nom du compte
    // Microsoft et n'est pas déjà pris ; sinon le joueur choisit au premier
    // passage (« Je suis… »).
    private static function unclaimedPlayerNamed(?string $name): ?Player
    {
        $player = $name ? Player::findByName($name) : null;

        return $player && ! User::query()->where('player_id', $player->id)->exists() ? $player : null;
    }
}
