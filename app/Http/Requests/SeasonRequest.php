<?php

namespace App\Http\Requests;

use App\Models\Season;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SeasonRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:100'],
            'starts_on' => [$required, 'date_format:Y-m-d'],
            'ends_on' => [$required, 'date_format:Y-m-d'],
            'target_score' => ['sometimes', 'integer', 'min:2', 'max:99'],
        ];
    }

    // Dates cohérentes et pas de chevauchement : au plus une saison en cours.
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            /** @var Season|null $season */
            $season = $this->route('season');
            $starts = $this->input('starts_on', $season?->starts_on?->toDateString());
            $ends = $this->input('ends_on', $season?->ends_on?->toDateString());
            if ($ends < $starts) {
                $validator->errors()->add('ends_on', 'La fin doit être après le début.');

                return;
            }
            $overlap = Season::query()
                ->when($season, fn ($q) => $q->whereKeyNot($season->id))
                ->whereDate('starts_on', '<=', $ends)
                ->whereDate('ends_on', '>=', $starts)
                ->first();
            if ($overlap) {
                $validator->errors()->add('starts_on', "Ces dates chevauchent la saison « {$overlap->name} ».");
            }
            if ($season && $season->games()->where(fn ($q) => $q->whereDate('played_on', '<', $starts)->orWhereDate('played_on', '>', $ends))->exists()) {
                $validator->errors()->add('starts_on', 'Des matchs de la saison tomberaient hors de ces dates.');
            }
        }];
    }
}
