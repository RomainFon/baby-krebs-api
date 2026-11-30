<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SeasonRequest;
use App\Http\Resources\SeasonDetailResource;
use App\Http\Resources\SeasonResource;
use App\Models\Season;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class SeasonController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return SeasonResource::collection(
            Season::query()->withCount('games')->orderByDesc('starts_on')->get(),
        );
    }

    public function show(Season $season): SeasonDetailResource
    {
        return new SeasonDetailResource($season);
    }

    public function store(SeasonRequest $request): SeasonDetailResource
    {
        return new SeasonDetailResource(Season::create($request->validated()));
    }

    public function update(SeasonRequest $request, Season $season): SeasonDetailResource
    {
        $season->update($request->validated());

        return new SeasonDetailResource($season);
    }

    // Supprime aussi ses matchs (cascade) : à n'utiliser que pour une saison
    // créée par erreur.
    public function destroy(Season $season): Response
    {
        $season->delete();

        return response()->noContent();
    }
}
