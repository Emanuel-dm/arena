<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Normalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Orquestacion de alto nivel de autenticacion.
 *
 * - register(): crea usuario + emite access+refresh (nueva familia).
 * - login(): verifica credenciales (bcrypt), chequea status, emite tokens.
 * - refresh(): rota refresh presentado, emite nuevo access+refresh.
 * - logout(): revoca el refresh presentado (sesion actual).
 * - logoutAll(): revoca todos los refresh del usuario (todas las sesiones).
 *
 * Nunca retorna `null` con detalles especificos: usa excepciones genericas
 * que se traducen a 401 en el controller para no leakear si fallo email o
 * password.
 */
final class AuthService
{
    /** @var list<string> */
    private array $defaultScopes;

    public function __construct(
        private readonly JwtIssuer $jwt,
        private readonly RefreshTokenService $refreshTokens,
    ) {
        // Scopes por defecto en Fase 01. Se amplian en fases posteriores.
        $this->defaultScopes = ['player:read'];
    }

    /**
     * @return array{user: User, access_token: string, access_expires_at: \DateTimeImmutable, refresh_token: string}
     */
    public function register(
        string $email,
        string $username,
        string $password,
        string $displayName,
        ?string $ip = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($email, $username, $password, $displayName, $ip, $userAgent) {
            $user = User::create([
                'email' => Normalizer::email($email),
                'username' => Normalizer::username($username),
                'display_name' => trim($displayName),
                'password_hash' => Hash::make($password),
                'status' => UserStatus::Active,
            ]);

            return $this->issueSessionFor($user, $ip, $userAgent);
        });
    }

    /**
     * @return array{user: User, access_token: string, access_expires_at: \DateTimeImmutable, refresh_token: string}|null
     */
    public function login(
        string $email,
        string $password,
        ?string $ip = null,
        ?string $userAgent = null,
    ): ?array {
        $normalized = Normalizer::email($email);
        /** @var User|null $user */
        $user = User::where('email', $normalized)->first();

        if ($user === null) {
            // Hash dummy para no hacer timing-oracle entre email valido/invalido.
            // Nunca va a dar true; solo iguala el costo computacional.
            Hash::check($password, self::dummyBcrypt());

            return null;
        }

        if (! Hash::check($password, $user->password_hash)) {
            return null;
        }

        if (! $user->status->canAuthenticate()) {
            return null;
        }

        $user->update(['last_login_at' => Carbon::now()]);

        return $this->issueSessionFor($user, $ip, $userAgent);
    }

    /**
     * @return array{user: User, access_token: string, access_expires_at: \DateTimeImmutable, refresh_token: string}|null
     */
    public function refresh(
        string $presentedRefreshToken,
        ?string $ip = null,
        ?string $userAgent = null,
    ): ?array {
        $rotation = $this->refreshTokens->rotate($presentedRefreshToken, $ip, $userAgent);
        if ($rotation === null) {
            return null;
        }

        /** @var User $user */
        $user = User::findOrFail($rotation['model']->user_id);

        $access = $this->jwt->issueAccessToken($user, $this->defaultScopes);

        return [
            'user' => $user,
            'access_token' => $access['token'],
            'access_expires_at' => $access['expires_at'],
            'refresh_token' => $rotation['token'],
        ];
    }

    public function logout(string $presentedRefreshToken): bool
    {
        return $this->refreshTokens->revokeToken($presentedRefreshToken);
    }

    public function logoutAll(string $userId): int
    {
        return $this->refreshTokens->revokeAllForUser($userId);
    }

    private static ?string $dummyBcrypt = null;

    private static function dummyBcrypt(): string
    {
        return self::$dummyBcrypt ??= password_hash(
            'dummy-' . bin2hex(random_bytes(8)),
            PASSWORD_BCRYPT,
            ['cost' => (int) config('hashing.bcrypt.rounds', 12)],
        );
    }

    /**
     * @return array{user: User, access_token: string, access_expires_at: \DateTimeImmutable, refresh_token: string}
     */
    private function issueSessionFor(User $user, ?string $ip, ?string $userAgent): array
    {
        $access = $this->jwt->issueAccessToken($user, $this->defaultScopes);
        $refresh = $this->refreshTokens->issueNewFamily($user, $ip, $userAgent);

        return [
            'user' => $user,
            'access_token' => $access['token'],
            'access_expires_at' => $access['expires_at'],
            'refresh_token' => $refresh['token'],
        ];
    }
}
