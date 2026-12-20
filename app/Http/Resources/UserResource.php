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
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            // Joueur rattaché par l'admin (null pour un admin qui ne joue pas).
            'player' => $this->player ? ['id' => $this->player->id, 'name' => $this->player->name] : null,
        ];
    }
}
