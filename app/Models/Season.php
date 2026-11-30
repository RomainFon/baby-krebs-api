<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Saison de ligue : chacun repart à 1000 d'Elo (LeagueRatings). Les saisons
 * ne se chevauchent pas, il y a donc au plus une saison en cours.
 *
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 */
#[Fillable(['name', 'starts_on', 'ends_on', 'target_score'])]
class Season extends Model
{
    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_CURRENT = 'current';

    public const STATUS_FINISHED = 'finished';

    protected $attributes = ['target_score' => 10];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'target_score' => 'integer',
        ];
    }

    public function games(): HasMany
    {
        return $this->hasMany(LeagueGame::class);
    }

    public function status(): string
    {
        $today = today();

        return match (true) {
            $today->lt($this->starts_on) => self::STATUS_UPCOMING,
            $today->gt($this->ends_on) => self::STATUS_FINISHED,
            default => self::STATUS_CURRENT,
        };
    }
}
