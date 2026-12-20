<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class MicrosoftAuthTest extends TestCase
{
    use RefreshDatabase;

    private function fakeMicrosoftUser(string $id, string $upn, ?string $mail = null): void
    {
        $user = (new SocialiteUser)->setRaw(['mail' => $mail, 'userPrincipalName' => $upn])
            ->map(['id' => $id, 'email' => $upn, 'name' => 'Test']);

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('microsoft')->andReturn($provider);
    }

    public function test_redirects_to_microsoft(): void
    {
        $this->get('/api/auth/microsoft/redirect')
            ->assertRedirectContains('login.microsoftonline.com');
    }

    public function test_unknown_account_is_refused(): void
    {
        $this->fakeMicrosoftUser('ms-1', 'inconnu@outlook.fr');

        $this->get('/api/auth/microsoft/callback')
            ->assertRedirect(config('app.frontend_url').'/login?error=unauthorized');
        $this->assertGuest();
    }

    public function test_existing_admin_is_logged_in_and_linked(): void
    {
        $admin = User::factory()->create(['email' => 'romain@exemple.fr']);
        // Email pro dans `mail`, identifiant différent dans `userPrincipalName`.
        $this->fakeMicrosoftUser('ms-42', 'rfontaine@tenant.onmicrosoft.com', 'Romain@Exemple.fr');

        $this->get('/api/auth/microsoft/callback')
            ->assertRedirect(config('app.frontend_url').'/admin');

        $this->assertAuthenticatedAs($admin);
        $this->assertSame('ms-42', $admin->fresh()->microsoft_id);
    }

    public function test_password_login_can_be_disabled(): void
    {
        $this->withHeader('Referer', config('app.frontend_url'));
        $admin = User::factory()->create(['password' => 'password']);
        config(['app.password_login' => false]);

        $this->getJson('/api/session')->assertOk()
            ->assertJsonPath('data', null)->assertJsonPath('password_login', false);
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'password'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_password_login_is_off_by_default_in_production(): void
    {
        $initial = ['env' => $_ENV['APP_ENV'] ?? null, 'server' => $_SERVER['APP_ENV'] ?? null];
        try {
            foreach (['production' => false, 'local' => true] as $env => $expected) {
                $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $env;
                $this->assertSame($expected, (require config_path('app.php'))['password_login'], $env);
            }
        } finally {
            $_ENV['APP_ENV'] = $initial['env'];
            $_SERVER['APP_ENV'] = $initial['server'];
            if ($initial['server'] === null) {
                unset($_SERVER['APP_ENV']);
            }
        }
    }

    public function test_opening_the_site_updates_last_seen(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->getJson('/api/users')->assertJsonPath('data.0.last_seen_at', null);

        $this->travelTo('2026-12-20 10:00:00');
        $this->actingAs($admin)->getJson('/api/session')
            ->assertJsonPath('data.last_seen_at', now()->toIso8601String());
        $this->assertTrue($admin->fresh()->last_seen_at->equalTo(now()));
    }

    public function test_microsoft_error_redirects_with_message(): void
    {
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andThrow(new \RuntimeException('invalid state'));
        Socialite::shouldReceive('driver')->with('microsoft')->andReturn($provider);

        $this->get('/api/auth/microsoft/callback')
            ->assertRedirect(config('app.frontend_url').'/login?error=microsoft');
    }
}
