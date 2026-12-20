<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): Response
    {
        abort_unless(config('app.password_login'), 403, 'Connexion par mot de passe désactivée : utilise Microsoft.');

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Mot de passe : admins seulement (les joueurs passent par Microsoft
        // et n'en ont pas).
        $credentials['is_admin'] = true;
        if (! Auth::attempt($credentials, remember: true)) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $request->session()->regenerate();
        $request->user()->markSeen();

        return response()->noContent();
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    // Route publique, appelée au démarrage de la SPA : ne répond jamais 401
    // pour un visiteur, juste "data": null. `password_login` dit à la page de
    // connexion si elle doit proposer le mot de passe.
    public function session(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');

        $user?->markSeen();

        return response()->json([
            'data' => $user ? new UserResource($user) : null,
            'password_login' => config('app.password_login'),
        ]);
    }
}
