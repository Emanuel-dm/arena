<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use DateInterval;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Lcobucci\Clock\SystemClock;
use DateTimeZone;

/**
 * Verifica access tokens RS256 emitidos por Laravel.
 *
 * - Rechaza algoritmos distintos a RS256 (lcobucci solo acepta el signer que le damos).
 * - Valida iss, aud, exp con leeway configurable.
 * - Soporta multiples kid: busca la clave publica por kid en config.
 */
final class JwtVerifier
{
    /**
     * @param  array<string, string>  $publicKeysByKid  kid => path PEM
     */
    public function __construct(
        private readonly string $issuer,
        private readonly string $audience,
        private readonly array $publicKeysByKid,
        private readonly int $leewaySeconds = 5,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            issuer: (string) config('jwt.issuer'),
            audience: (string) config('jwt.audience'),
            publicKeysByKid: (array) config('jwt.verifier_keys', []),
            leewaySeconds: (int) config('jwt.leeway', 5),
        );
    }

    /**
     * Devuelve el token verificado o null si es invalido.
     */
    public function verify(string $jwt): ?UnencryptedToken
    {
        try {
            $parser = new Parser(new JoseEncoder());
            $token = $parser->parse($jwt);
        } catch (\Throwable) {
            return null;
        }

        if (! $token instanceof UnencryptedToken) {
            return null;
        }

        $headers = $token->headers();
        $alg = (string) $headers->get('alg');
        if ($alg !== 'RS256') {
            return null;
        }

        $kid = (string) ($headers->get('kid') ?? '');
        $keyPath = $this->publicKeysByKid[$kid] ?? null;
        if ($keyPath === null || ! is_file($keyPath)) {
            return null;
        }

        $clock = new SystemClock(new DateTimeZone('UTC'));
        $validator = new Validator();
        $constraints = [
            new SignedWith(new Sha256(), InMemory::file($keyPath)),
            new IssuedBy($this->issuer),
            new PermittedFor($this->audience),
            new LooseValidAt($clock, new DateInterval("PT{$this->leewaySeconds}S")),
        ];

        try {
            $validator->assert($token, ...$constraints);
        } catch (\Throwable) {
            return null;
        }

        return $token;
    }
}
