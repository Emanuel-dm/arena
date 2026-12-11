<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\RefreshToken;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Emision, rotacion y deteccion de reuso de refresh tokens con familias.
 *
 * - Un "family" es el linaje de un token desde el login original.
 *   Cada rotacion hereda el family_id del padre.
 * - El token opaco entregado al cliente nunca se almacena en claro: solo SHA-256.
 * - Rotacion: emite nuevo token, revoca el presentado, enlaza `replaced_by_jti`.
 * - Reuso detectado (presentar un token ya revocado): se revoca TODA LA FAMILIA
 *   afectada. Otras familias del mismo usuario (otros dispositivos) siguen vivas.
 * - Logout de todas las sesiones usa `revokeAllForUser`.
 */
final class RefreshTokenService
{
    public function __construct(
        private readonly int $ttlSeconds = 2_592_000, // 30 dias
        /**
         * Ventana de gracia para rotaciones concurrentes del mismo token.
         * Dentro de este margen (en segundos), una llamada a rotate() que
         * encuentre el token ya revocado+reemplazado se trata como duplicado
         * benigno y devuelve null sin tocar la familia. Fuera del margen es
         * reuso real y revoca la familia entera.
         */
        private readonly int $concurrencyGraceSeconds = 10,
    ) {
    }

    /**
     * Emite un refresh token iniciando una NUEVA familia (uso: login/register).
     *
     * @return array{jti: string, token: string, family_id: string, model: RefreshToken}
     */
    public function issueNewFamily(
        User $user,
        ?string $ip = null,
        ?string $userAgent = null,
    ): array {
        return $this->createToken(
            user: $user,
            familyId: Uuid7::toString(),
            ip: $ip,
            userAgent: $userAgent,
            replacesJti: null,
        );
    }

    /**
     * Intenta rotar un token. Retorna el nuevo par o null.
     *
     * - Si el token no existe, esta expirado o es desconocido: null.
     * - Si el token esta revocado (REUSO): revoca toda su familia y retorna null.
     * - Si el usuario no puede autenticar (status != active o soft-deleted):
     *   revoca la familia y retorna null.
     * - En exito: emite un token nuevo en la misma familia y revoca el presentado.
     *
     * @return array{jti: string, token: string, family_id: string, model: RefreshToken}|null
     */
    public function rotate(
        string $presentedToken,
        ?string $ip = null,
        ?string $userAgent = null,
    ): ?array {
        $hash = self::hash($presentedToken);

        return DB::transaction(function () use ($hash, $ip, $userAgent) {
            /** @var RefreshToken|null $existing */
            $existing = RefreshToken::where('token_hash', $hash)->lockForUpdate()->first();

            if ($existing === null) {
                return null;
            }

            if ($existing->isRevoked()) {
                // Distinguir doble rotacion concurrente (benigna) de reuso real.
                // Si el token ya fue reemplazado hace poco (< graceSeconds) por
                // otro jti, asumimos que un cliente duplico la peticion mientras
                // la primera se completaba: devolvemos null sin matar la familia.
                // Fuera de la ventana => reuso real => revocar la familia.
                $recentlyReplaced = $existing->replaced_by_jti !== null
                    && $existing->revoked_at !== null
                    && $existing->revoked_at->diffInSeconds(Carbon::now()) <= $this->concurrencyGraceSeconds;

                if (! $recentlyReplaced) {
                    $this->revokeFamily($existing->family_id);
                }

                return null;
            }

            if ($existing->expires_at->isPast()) {
                return null;
            }

            /** @var User|null $user */
            $user = User::withTrashed()->find($existing->user_id);
            if ($user === null || $user->trashed() || ! $user->status->canAuthenticate()) {
                $this->revokeFamily($existing->family_id);

                return null;
            }

            return $this->createToken(
                user: $user,
                familyId: $existing->family_id,
                ip: $ip,
                userAgent: $userAgent,
                replacesJti: $existing->jti,
            );
        });
    }

    /**
     * Revoca solo la familia dada. Idempotente.
     */
    public function revokeFamily(string $familyId): int
    {
        return RefreshToken::where('family_id', $familyId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);
    }

    /**
     * Revoca un token individual (logout de la sesion actual). Idempotente.
     * No revoca otros tokens de la misma familia, pero al no poder rotar mas
     * desde este la familia queda efectivamente cerrada.
     */
    public function revokeToken(string $presentedToken): bool
    {
        $hash = self::hash($presentedToken);

        $updated = RefreshToken::where('token_hash', $hash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);

        return $updated > 0;
    }

    /**
     * Revoca todas las familias del usuario (logout-all). Idempotente.
     */
    public function revokeAllForUser(string $userId): int
    {
        return RefreshToken::where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);
    }

    public static function hash(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * @return array{jti: string, token: string, family_id: string, model: RefreshToken}
     */
    private function createToken(
        User $user,
        string $familyId,
        ?string $ip,
        ?string $userAgent,
        ?string $replacesJti,
    ): array {
        $jti = Uuid7::toString();
        $token = bin2hex(random_bytes(32));
        $now = Carbon::now();

        $model = RefreshToken::create([
            'jti' => $jti,
            'user_id' => $user->id,
            'family_id' => $familyId,
            'token_hash' => self::hash($token),
            'issued_at' => $now,
            'expires_at' => $now->copy()->addSeconds($this->ttlSeconds),
            'created_ip' => $ip,
            'user_agent' => $userAgent,
        ]);

        if ($replacesJti !== null) {
            RefreshToken::where('jti', $replacesJti)->update([
                'revoked_at' => $now,
                'replaced_by_jti' => $jti,
            ]);
        }

        return [
            'jti' => $jti,
            'token' => $token,
            'family_id' => $familyId,
            'model' => $model,
        ];
    }
}
