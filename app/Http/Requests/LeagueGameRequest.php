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

            $day = $this->input('played_on');
            $last = min($season->ends_on->toDateString(), today()->toDateString());
            if ($day < $season->starts_on->toDateString() || $day > $last) {
                $validator->errors()->add('played_on', 'La date doit être dans la saison, et pas dans le futur.');
            }
        }];
    }
}
