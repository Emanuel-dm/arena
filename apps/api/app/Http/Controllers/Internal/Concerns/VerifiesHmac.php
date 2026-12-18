<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\Concerns;

use App\Domain\Chat\Services\HmacVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SW-05.3: trait compartido para endpoints internos que requieren HMAC.
 * Replica la canónica de SW-04 (METHOD+PATH+TS+NONCE+HEX(SHA256(body))).
 */
trait VerifiesHmac
{
    /**
     * @return array{0: ?JsonResponse, 1: string, 2: string} [response|null, kid, nonce]
     *                                                       response != null => fallo HMAC: retornar directamente.
     */
    protected function verifyHmacOrFail(Request $request, HmacVerifier $hmac): array
    {
        $kid = (string) $request->header('X-Arena-Kid', '');
        $timestamp = (string) $request->header('X-Arena-Timestamp', '');
        $nonce = (string) $request->header('X-Arena-Nonce', '');
        $signature = (string) $request->header('X-Arena-Signature', '');

        $rawBody = $request->getContent();
        if (strlen($rawBody) > (int) config('arena.hmac.max_body_bytes', 1_048_576)) {
            return [
                response()->json(['message' => 'Body too large.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE),
                $kid,
                $nonce,
            ];
        }

        $method = strtoupper($request->method());
        $path = '/'.ltrim($request->path(), '/');
        $qs = $request->getQueryString();
        if ($qs !== null && $qs !== '') {
            $path .= '?'.$qs;
        }

        $code = $hmac->verifyAndReserve($method, $path, $rawBody, $kid, $timestamp, $nonce, $signature);

        $status = match ($code) {
            HmacVerifier::CODE_OK => null,
            HmacVerifier::CODE_BAD_HEADERS,
            HmacVerifier::CODE_UNKNOWN_KID,
            HmacVerifier::CODE_TIMESTAMP_SKEW,
            HmacVerifier::CODE_BAD_SIGNATURE => Response::HTTP_UNAUTHORIZED,
            HmacVerifier::CODE_NONCE_REPLAY => Response::HTTP_CONFLICT,
            default => Response::HTTP_UNAUTHORIZED,
        };

        if ($status !== null) {
            return [response()->json(['message' => $code], $status), $kid, $nonce];
        }

        return [null, $kid, $nonce];
    }
}
