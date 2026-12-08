<?php

namespace App\Http\Requests;

use App\Models\LeagueGame;
use App\Models\Season;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Saisie (ou correction par un admin) d'un match de ligue : 4 joueurs
 * différents à leur poste, une seule manche au score cible de la saison.
 */
class LeagueGameRequest extends FormRequest
{
    public const PLAYER_FIELDS = ['a_keeper_id', 'a_attacker_id', 'b_keeper_id', 'b_attacker_id'];

    // Buteurs, facultatifs par côté.
    public const GOAL_FIELDS = ['a_keeper_goals', 'a_attacker_goals', 'b_keeper_goals', 'b_attacker_goals'];

    public function rules(): array
    {
        $rules = [
            'played_on' => ['required', 'date_format:Y-m-d'],
            'score_a' => ['required', 'integer', 'min:0', 'max:99'],
            'score_b' => ['required', 'integer', 'min:0', 'max:99'],
        ];
        foreach (self::PLAYER_FIELDS as $field) {
            $rules[$field] = ['required', 'integer', 'exists:players,id'];
        }
        foreach (self::GOAL_FIELDS as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'integer', 'min:0', 'max:99'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            'a_keeper_id' => 'gardien A',
            'a_attacker_id' => 'attaquant A',
            'b_keeper_id' => 'gardien B',
            'b_attacker_id' => 'attaquant B',
            'played_on' => 'date',
        ];
    }

    public function season(): Season
    {
        $game = $this->route('leagueGame');

        return $game instanceof LeagueGame ? $game->season : $this->route('season');
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $season = $this->season();

            $ids = array_map(fn ($f) => (int) $this->input($f), self::PLAYER_FIELDS);
            if (count(array_unique($ids)) !== 4) {
                $validator->errors()->add('a_keeper_id', 'Il faut 4 joueurs différents.');
            }

            $target = $season->target_score;
            [$a, $b] = [(int) $this->input('score_a'), (int) $this->input('score_b')];
            if (! (($a === $target && $b < $target) || ($b === $target && $a < $target))) {
                $validator->errors()->add('score_a', "Score invalide : une équipe doit avoir exactement {$target}, l'autre moins.");
            }

            // Buteurs d'un côté : les deux ou aucun, et leur total = ses points.
            foreach (['a' => $a, 'b' => $b] as $side => $points) {
                $keeper = $this->input("{$side}_keeper_goals");
                $attacker = $this->input("{$side}_attacker_goals");
                if ($keeper === null && $attacker === null) {
                    continue;
                }
                if ($keeper === null || $attacker === null || (int) $keeper + (int) $attacker !== $points) {
                    $validator->errors()->add("{$side}_keeper_goals", "Buteurs : le gardien et l'attaquant doivent totaliser les {$points} points de leur équipe.");
                }
            }

            $day = $this->input('played_on');
            $last = min($season->ends_on->toDateString(), today()->toDateString());
            if ($day < $season->starts_on->toDateString() || $day > $last) {
                $validator->errors()->add('played_on', 'La date doit être dans la saison, et pas dans le futur.');
            }
        }];
    }
}
