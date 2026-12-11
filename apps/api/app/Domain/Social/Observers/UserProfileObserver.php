<?php

declare(strict_types=1);

namespace App\Domain\Social\Observers;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Models\PlayerProfile;

final class UserProfileObserver
{
    /**
     * Crea un PlayerProfile por defecto cuando se crea un User.
     * Idempotente: no toca el perfil si ya existe.
     */
    public function created(User $user): void
    {
        if (PlayerProfile::where('user_id', $user->id)->exists()) {
            return;
        }

        PlayerProfile::create([
            'user_id' => $user->id,
            // Semilla determinista basada en el user id: evita colisiones
            // sin ser adivinable. El avatar visual se genera cliente-side.
            'avatar_seed' => substr(hash('sha256', 'avatar:' . $user->id), 0, 32),
            'banner_color' => '#2a2a2a',
        ]);
    }
}
