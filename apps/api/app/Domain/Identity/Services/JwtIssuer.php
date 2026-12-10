<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use DateTimeImmutable;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use RuntimeException;

/**
 * Emite access tokens JWT firmados con RS256.
 *
 * Solo esta clase conoce la clave privada. La carga una vez por request y
 * nunca la expone en logs, respuestas ni frontend. Para rotar la clave,
 * ver `config/jwt.php` y docs/security/jwt-key-rotation.md.
 */
final class JwtIssuer
{
    private Configuration $config;

    public function __construct(
        private readonly string $issuer,
        private readonly string $audience,
        private readonly int $accessTtl,
        private readonly string $activeKid,
        string $privateKeyPath,
        string $publicKeyPath,
    ) {
        // Configuration exige ambas claves aunque aqui solo firmamos.
        $this->config = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::file($privateKeyPath),
            InMemory::file($publicKeyPath),
        );
    }

    public static function fromConfig(): self
    {
        $priv = (string) config('jwt.signing.private_key_path');
        $kid = (string) config('jwt.active_kid');
        $pub = (string) (config("jwt.verifier_keys.$kid") ?? '');

        if (! is_file($priv)) {
            throw new RuntimeException("JWT private key not found at [$priv]");
        }
        if (! is_file($pub)) {
            throw new RuntimeException("JWT public key for kid [$kid] not found at [$pub]");
        }

        return new self(
            issuer: (string) config('jwt.issuer'),
            audience: (string) config('jwt.audience'),
            accessTtl: (int) config('jwt.access_ttl'),
            activeKid: $kid,
            privateKeyPath: $priv,
            publicKeyPath: $pub,
        );
    }

    /**
     * @param  list<string>  $scopes
     * @return array{token: string, jti: string, expires_at: DateTimeImmutable}
     */
    public function issueAccessToken(User $user, array $scopes): array
    {
        $now = new DateTimeImmutable();
        $exp = $now->modify("+{$this->accessTtl} seconds");
        $jti = Uuid7::toString();

        $token = $this->config->builder()
            ->issuedBy($this->issuer)
            ->permittedFor($this->audience)
            ->relatedTo((string) $user->id)
            ->identifiedBy($jti)
            ->issuedAt($now)
            ->expiresAt($exp)
            ->withHeader('kid', $this->activeKid)
            ->withClaim('scope', $scopes)
            ->getToken($this->config->signer(), $this->config->signingKey());

        return [
            'token' => $token->toString(),
            'jti' => $jti,
            'expires_at' => $exp,
        ];
    }
}
