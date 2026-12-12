<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Domain\Chat\Services\ChatBatchPersister;
use App\Domain\Chat\Services\HmacVerifier;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * POST /internal/chat/batch
 *
 * Endpoint INTERNO: trafico publico filtrado por Nginx (SW-04.1 decision 8)
 * + middleware EnforceInternalOrigin como defensa en profundidad.
 *
 * HMAC: todo payload va firmado (SW-04.1 §A). Verificacion incluye reserva
 * atomica de nonce (precision A).
 *
 * Idempotencia: cada mensaje del batch lleva message_id; INSERT ON CONFLICT
 * DO NOTHING garantiza que un retry no duplica.
 */
final class ChatBatchController extends Controller
{
    public function __construct(
        private readonly HmacVerifier $hmac,
        private readonly ChatBatchPersister $persister,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        // Headers HMAC.
        $kid = (string) $request->header('X-Arena-Kid', '');
        $timestamp = (string) $request->header('X-Arena-Timestamp', '');
        $nonce = (string) $request->header('X-Arena-Nonce', '');
        $signature = (string) $request->header('X-Arena-Signature', '');

        $rawBody = $request->getContent();
        if (strlen($rawBody) > (int) config('arena.hmac.max_body_bytes', 1_048_576)) {
            return response()->json(['message' => 'Body too large.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $method = strtoupper($request->method());
        $path = '/' . ltrim($request->path(), '/');
        $qs = $request->getQueryString();
        if ($qs !== null && $qs !== '') {
            $path .= '?' . $qs;
        }

        $code = $this->hmac->verifyAndReserve($method, $path, $rawBody, $kid, $timestamp, $nonce, $signature);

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
            return response()->json(['message' => $code], $status);
        }

        // Parse body despues de que la firma pase.
        try {
            $payload = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            // body invalido pero firma valida: mantener nonce reservado (error de app).
            return response()->json(['message' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        if (! is_array($payload) || ! isset($payload['messages']) || ! is_array($payload['messages'])) {
            return response()->json(['message' => 'invalid_shape'], Response::HTTP_BAD_REQUEST);
        }
        $messages = $payload['messages'];
        if (count($messages) > 500) {
            return response()->json(['message' => 'too_many_messages'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->persister->persist($messages);
        } catch (Throwable $e) {
            // 5xx recuperable de infra -> liberar nonce para permitir retry legitimo.
            $this->hmac->releaseNonce($kid, $nonce);
            report($e);

            return response()->json(['message' => 'persist_failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return response()->json([
            'inserted' => $result['inserted'],
            'skipped' => $result['skipped'],
            'rejected' => $result['rejected'],
        ], Response::HTTP_ACCEPTED);
    }
}
