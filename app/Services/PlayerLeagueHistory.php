<?php

namespace App\Services;

use App\Models\LeagueGame;
use App\Models\Player;
use App\Models\Season;
use Illuminate\Support\Collection;

/**
 * Ligue vue d'un joueur, pour sa fiche : bilan par saison (place au
 * classement Elo général, Elo, matchs) et ses matchs de ligue comptés,
 * au même format que ses matchs de tournoi.
 */
class PlayerLeagueHistory
{
    public function __construct(private LeagueRatings $ratings) {}

    /**
     * @return array{seasons: list<array<string, mixed>>, games: Collection<int, array<string, mixed>>, partners: array<int, array{played:int, wins:int}>}
     */
    public function for(Player $player): array
    {
        $id = $player->id;
        $games = LeagueGame::query()->counted()
            ->where(fn ($q) => $q->where('a_keeper_id', $id)->orWhere('a_attacker_id', $id)
                ->orWhere('b_keeper_id', $id)->orWhere('b_attacker_id', $id))
            ->get();
        $names = Player::query()->pluck('name', 'id');

        $seasons = [];
        $deltas = [];
        foreach (Season::query()->whereIn('id', $games->pluck('season_id')->unique())->orderByDesc('starts_on')->get() as $season) {
            $computed = $this->ratings->compute($season);
            $deltas += $computed['deltas'];
            $line = $computed['players'][$id] ?? null;
            if (! $line) {
                continue;
            }
            // Même ordre que le classement de la saison (Elo, puis matchs).
            $ranked = collect($computed['players'])
                ->filter(fn ($l) => $l['games'] >= LeagueRatings::MIN_GAMES)
                ->sortBy([['elo', 'desc'], ['games', 'desc']])
                ->keys()->values();
            $rank = $ranked->search($id);
            $seasons[] = [
                'id' => $season->id,
                'name' => $season->name,
                'status' => $season->status(),
                'starts_on' => $season->starts_on->toDateString(),
                'ends_on' => $season->ends_on->toDateString(),
                'rank' => $rank === false ? null : $rank + 1,
                'ranked_count' => $ranked->count(),
                'elo' => $line['elo'],
                'games' => $line['games'],
                'wins' => $line['wins'],
                // Elo général après chaque match (départ à START), et record.
                'start' => LeagueRatings::START,
                'peak' => max(array_column($computed['history'][$id] ?? [], 'elo') ?: [LeagueRatings::START]),
                'history' => array_map(
                    fn ($h) => ['played_on' => $h['played_on'], 'elo' => $h['elo']],
                    $computed['history'][$id] ?? [],
                ),
            ];
        }

        $partners = [];
        $rows = $games->map(function (LeagueGame $g) use ($id, $names, $deltas, $seasons, &$partners) {
            $own = $g->sideOf($id);
            $other = $own === 'a' ? 'b' : 'a';
            $post = $g->{"{$own}_keeper_id"} === $id ? 'keeper' : 'attacker';
            $partnerId = $g->{"{$own}_".($post === 'keeper' ? 'attacker' : 'keeper').'_id'};
            $for = $g->{"score_{$own}"};
            $against = $g->{"score_{$other}"};
            $partners[$partnerId] ??= ['played' => 0, 'wins' => 0];
            $partners[$partnerId]['played']++;
            $partners[$partnerId]['wins'] += (int) ($for > $against);

            return [
                'kind' => 'league',
                'id' => $g->id,
                'season_id' => $g->season_id,
                'season_name' => collect($seasons)->firstWhere('id', $g->season_id)['name'] ?? null,
                'partner_name' => $names[$partnerId] ?? '?',
                'opponent_name' => ($names[$g->{"{$other}_keeper_id"}] ?? '?').' & '.($names[$g->{"{$other}_attacker_id"}] ?? '?'),
                'score_for' => $for,
                'score_against' => $against,
                'goals_scored' => $g->{"{$own}_{$post}_goals"},
                'keeper' => $post === 'keeper',
                'elo_delta' => $deltas[$g->id][$id] ?? null,
                // Jour du match, à l'heure de la saisie (pour l'ordre).
                'played_at' => $g->played_on->copy()->setTimeFrom($g->created_at)->toIso8601String(),
            ];
        });

        return ['seasons' => $seasons, 'games' => $rows, 'partners' => $partners];
    }
}
