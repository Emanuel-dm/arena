<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\RefreshToken;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Emision, rotacion y deteccion de reuso de refresh tokens.
 *
 * El token opaco entregado al cliente nunca se almacena en claro: persistimos
 * solo su SHA-256. La rotacion emite un token nuevo y marca al anterior como
 * revocado + enlaza `replaced_by_jti`. Si alguien intenta reutilizar un token
 * ya rotado, revocamos TODA la familia (cadena transitiva) del usuario para
 * invalidar la sesion comprometida.
 */
final class RefreshTokenService
{
    public function __construct(
        private readonly int $ttlSeconds = 2_592_000, // 30 dias
    ) {
    }

    /**
     * Emite un refresh token nuevo. Retorna [jti, tokenPlano, modelo].
     * El tokenPlano solo existe en memoria y debe entregarse al cliente.
     *
     * @return array{jti: string, token: string, model: RefreshToken}
     */
    public function issue(
        User $user,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $replacesJti = null,
    ): array {
        $jti = Uuid7::toString();
        $token = $this->randomTokenString();

        $model = RefreshToken::create([
            'jti' => $jti,
            'user_id' => $user->id,
            'token_hash' => self::hash($token),
            'issued_at' => Carbon::now(),
            'expires_at' => Carbon::now()->addSeconds($this->ttlSeconds),
            'created_ip' => $ip,
            'user_agent' => $userAgent,
        ]);

        if ($replacesJti !== null) {
            RefreshToken::where('jti', $replacesJti)->update([
                'revoked_at' => Carbon::now(),
                'replaced_by_jti' => $jti,
            ]);
        }

        return ['jti' => $jti, 'token' => $token, 'model' => $model];
    }

    /**
     * Intenta rotar un token. Si el token presentado esta activo, emite uno
     * nuevo y revoca el presentado. Si el token presentado esta REVOCADO
     * (posible reuso), revoca toda la familia del usuario y retorna null.
     * Tambien retorna null si el token no existe o esta expirado.
     *
     * @return array{jti: string, token: string, model: RefreshToken}|null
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
                // Reuso detectado: alguien presento un token ya rotado. Revocar toda la familia.
                $this->revokeAllForUser($existing->user_id);

                return null;
            }

            if ($existing->expires_at->isPast()) {
                return null;
            }

            /** @var User $user */
            $user = User::findOrFail($existing->user_id);

            return $this->issue($user, $ip, $userAgent, replacesJti: $existing->jti);
        });
    }

    /**
     * Revoca todos los refresh tokens activos del usuario. Idempotente.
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

    private function randomTokenString(): string
    {
        // 32 bytes = 256 bits de entropia, en hex (64 chars).
        return bin2hex(random_bytes(32));
    }
}
