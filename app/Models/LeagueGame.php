<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Match de ligue (2 contre 2, coéquipiers libres). Saisi par un des 4
 * joueurs : « en attente » jusqu'à ce qu'un adversaire le confirme ou le
 * conteste ; sans réponse, il compte au bout de AUTO_CONFIRM_HOURS. Un match
 * saisi par un admin est confirmé d'office.
 *
 * Saisie publique (demande du 2026-12-08) : n'importe qui, même sans compte,
 * peut saisir un match. Saisi sans compte, ou par un compte qui n'y a pas
 * joué, il est « anonyme » : jamais validé tout seul, un des 4 joueurs (ou
 * un admin) doit le confirmer.
 *
 * @property Carbon $played_on
 * @property Carbon $created_at
 */
#[Fillable([
    'season_id', 'played_on', 'a_keeper_id', 'a_attacker_id', 'b_keeper_id', 'b_attacker_id',
    'score_a', 'score_b', 'a_keeper_goals', 'a_attacker_goals', 'b_keeper_goals', 'b_attacker_goals', 'status', 'created_by', 'anonymous', 'confirmed_by', 'confirmed_at',
])]
class LeagueGame extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_DISPUTED = 'disputed';

    public const AUTO_CONFIRM_HOURS = 48;

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected function casts(): array
    {
        return [
            'played_on' => 'date',
            'score_a' => 'integer',
            'score_b' => 'integer',
            'a_keeper_goals' => 'integer',
            'a_attacker_goals' => 'integer',
            'b_keeper_goals' => 'integer',
            'b_attacker_goals' => 'integer',
            'confirmed_at' => 'datetime',
            'anonymous' => 'boolean',
        ];
    }

    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Matchs qui comptent pour l'Elo : confirmés, ou en attente depuis 48 h (sauf saisie anonyme). */
    public function scopeCounted(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('status', self::STATUS_CONFIRMED)
            ->orWhere(fn (Builder $q) => $q
                ->where('status', self::STATUS_PENDING)
                ->where('anonymous', false)
                ->where('created_at', '<=', now()->subHours(self::AUTO_CONFIRM_HOURS))));
    }

    public function isCounted(): bool
    {
        return $this->status === self::STATUS_CONFIRMED
            || ($this->status === self::STATUS_PENDING && $this->autoConfirmAt()?->isPast());
    }

    /** Validation automatique (null : saisie anonyme, jamais validée toute seule). */
    public function autoConfirmAt(): ?Carbon
    {
        return $this->anonymous ? null : $this->created_at->copy()->addHours(self::AUTO_CONFIRM_HOURS);
    }

    /** @return array{a: list<int>, b: list<int>} joueurs de chaque côté */
    public function sides(): array
    {
        return [
            'a' => [$this->a_keeper_id, $this->a_attacker_id],
            'b' => [$this->b_keeper_id, $this->b_attacker_id],
        ];
    }

    /** Côté d'un joueur dans ce match ('a', 'b' ou null). */
    public function sideOf(?int $playerId): ?string
    {
        foreach ($this->sides() as $side => $ids) {
            if ($playerId !== null && in_array($playerId, $ids, true)) {
                return $side;
            }
        }

        return null;
    }

    /** Côté de celui qui a saisi le match (null : admin hors match ou saisie anonyme). */
    public function creatorSide(): ?string
    {
        return $this->anonymous ? null : $this->sideOf($this->creator?->player_id);
    }
}
