<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'is_admin' => (bool) $this->is_admin,
            // Joueur rattaché (null tant que le compte n'a pas choisi « Je suis… »).
            'player' => $this->player ? ['id' => $this->player->id, 'name' => $this->player->name] : null,
        ];
    }
}
