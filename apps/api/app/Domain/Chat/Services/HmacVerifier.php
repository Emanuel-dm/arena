<?php

declare(strict_types=1);

namespace App\Domain\Chat\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Verifica firmas HMAC-SHA-256 del canal /internal/chat/batch (SW-04.1 §A).
 *
 * Cumplimiento de precisiones:
 *   A) Reserva atomica del nonce via `SET NX EX`. Un unico request gana el slot.
 *   D) Timestamp y comparacion siempre en UTC.
 *
 * Ciclo de vida de un request:
 *   1. headers ok (barato)
 *   2. kid resuelto (barato)
 *   3. timestamp dentro de la ventana UTC (barato)
 *   4. firma HMAC == recomputada (constant-time)
 *   5. body size/shape (controller) <- fuera de este servicio
 *   6. reserva nonce SET NX EX
 *   7. insert en DB <- fuera de este servicio
 *   8. si DB cae con 5xx recuperable: llamar releaseNonce() para permitir retry.
 *
 * Nunca invierte el orden: la reserva atomica es despues de verificar firma
 * para no gastar escrituras en Redis en requests invalidos.
 */
final class HmacVerifier
{
    public const CODE_OK = 'ok';
    public const CODE_BAD_HEADERS = 'bad_headers';
    public const CODE_UNKNOWN_KID = 'unknown_kid';
    public const CODE_TIMESTAMP_SKEW = 'timestamp_skew';
    public const CODE_BAD_SIGNATURE = 'bad_signature';
    public const CODE_NONCE_REPLAY = 'nonce_replay';

    /**
     * @param  array<string, string>  $keysByKid  kid -> path PEM-like hex.
     */
    public function __construct(
        private readonly array $keysByKid,
        private readonly int $toleranceSeconds,
        private readonly int $nonceTtlSeconds,
    ) {
    }

    public static function fromConfig(): self
    {
        $raw = (array) config('arena.hmac.keys', []);
        $resolved = [];
        foreach ($raw as $kid => $path) {
            if (! is_string($path) || $path === '' || ! is_file($path)) {
                throw new RuntimeException("HMAC key for kid [$kid] not found at [$path]");
            }
            $secret = trim((string) file_get_contents($path));
            if (! preg_match('/^[0-9a-f]{64}$/', $secret)) {
                throw new RuntimeException("HMAC key [$kid] must be 64 hex chars");
            }
            $resolved[(string) $kid] = $secret;
        }

        return new self(
            keysByKid: $resolved,
            toleranceSeconds: (int) config('arena.hmac.timestamp_tolerance_seconds', 300),
            nonceTtlSeconds: (int) config('arena.hmac.nonce_ttl_seconds', 360),
        );
    }

    /**
     * Verifica firma + reserva atomica del nonce.
     *
     * Retorna CODE_OK si todo pasa (nonce ya reservado). Cualquier otro code
     * indica rechazo; el controller lo mapea al HTTP status apropiado.
     *
     * @return self::CODE_*
     */
    public function verifyAndReserve(
        string $method,
        string $path,
        string $rawBody,
        string $kid,
        string $timestamp,
        string $nonce,
        string $signature,
    ): string {
        // 1. Headers bien formados.
        if ($kid === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return self::CODE_BAD_HEADERS;
        }
        if (! ctype_digit($timestamp)) {
            return self::CODE_BAD_HEADERS;
        }
        if (! preg_match('/^[0-9a-f]{32}$/', $nonce)) {
            return self::CODE_BAD_HEADERS;
        }
        if (! preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return self::CODE_BAD_HEADERS;
        }

        // 2. kid resuelto.
        $secret = $this->keysByKid[$kid] ?? null;
        if ($secret === null) {
            return self::CODE_UNKNOWN_KID;
        }

        // 3. Timestamp en ventana UTC.
        $tsInt = (int) $timestamp;
        $nowUtc = Carbon::now('UTC')->timestamp;
        if (abs($nowUtc - $tsInt) > $this->toleranceSeconds) {
            return self::CODE_TIMESTAMP_SKEW;
        }

        // 4. Firma esperada: recomputar y comparar en tiempo constante.
        $canonical = $method . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $rawBody);
        $expected = hash_hmac('sha256', $canonical, $secret);
        if (! hash_equals($expected, $signature)) {
            return self::CODE_BAD_SIGNATURE;
        }

        // 5. Reserva atomica del nonce.
        $key = self::nonceKey($kid, $nonce);
        $reserved = Redis::connection('arena')->set(
            $key,
            (string) $tsInt,
            'EX',
            $this->nonceTtlSeconds,
            'NX',
        );
        if ($reserved === null || $reserved === false) {
            return self::CODE_NONCE_REPLAY;
        }

        return self::CODE_OK;
    }

    /**
     * Libera el nonce reservado ante fallos 5xx recuperables del persistor.
     * Idempotente: si ya no existe, no error.
     */
    public function releaseNonce(string $kid, string $nonce): void
    {
        Redis::connection('arena')->del(self::nonceKey($kid, $nonce));
    }

    public static function nonceKey(string $kid, string $nonce): string
    {
        // El prefijo 'arena:' lo pone la conexion de Redis automaticamente.
        return "hmac:nonce:$kid:$nonce";
    }
}
