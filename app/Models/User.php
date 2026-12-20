<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'microsoft_id', 'is_admin', 'player_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * Note la dernière connexion. Appelé à chaque ouverture du site par un
     * compte connecté, pas seulement au passage par Microsoft : la session
     * restant ouverte, cette date-là ne bougerait presque jamais.
     */
    public function markSeen(): void
    {
        $this->timestamps = false;
        $this->forceFill(['last_seen_at' => now()])->save();
        $this->timestamps = true;
    }

    /** Joueur rattaché au compte (saisie et confirmation des matchs de ligue). */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }
}
