<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;

// Déclaré dans routes/web.php (pas api.php) : voir le commentaire sur ces
// routes.
//
// Liste blanche (décision du 2026-12-03) : seuls les comptes créés par un
// admin (Admin › Joueurs (bouton « Donner l’accès »), email + joueur rattaché) peuvent se connecter. Un
// compte Microsoft inconnu est refusé, quel que soit le tenant.
class MicrosoftAuthController extends Controller
{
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
            return redirect($login.'?error=unauthorized');
        }

        if ($user->microsoft_id !== $microsoftUser->getId()) {
            $user->update(['microsoft_id' => $microsoftUser->getId()]);
        }

        Auth::login($user, remember: true);
        request()->session()->regenerate();

        return redirect($front.($user->is_admin ? '/admin' : '/ligue'));
    }
}
