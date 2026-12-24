<?php

namespace App\Http\Responses;

use App\Services\OAuth\InvalidClientMetadata;
use Illuminate\Http\JsonResponse;

/**
 * OAuth error bodies for the client registration endpoints.
 */
final class OAuthErrorResponse
{
    /**
     * A bearer-token failure (RFC 6750 §3): 401 invalid_token or 403 insufficient_scope.
     */
    public static function bearer(int $status, string $error, string $description): JsonResponse
    {
        $challenge = sprintf('Bearer error="%s", error_description="%s"', $error, addcslashes($description, '"\\'));

        return self::noStore(new JsonResponse([
            'error' => $error,
            'error_description' => $description,
        ], $status))->withHeaders(['WWW-Authenticate' => $challenge]);
    }

    /**
     * Rejected client metadata (RFC 7591 §3.2.2): always 400.
     */
    public static function invalidMetadata(InvalidClientMetadata $e): JsonResponse
    {
        return self::noStore(new JsonResponse([
            'error' => $e->error,
            'error_description' => $e->getMessage(),
        ], 400));
    }

    /**
     * Registration responses carry credentials; RFC 7591 §3.2 has them uncached.
     */
    public static function noStore(JsonResponse $response): JsonResponse
    {
        return $response->withHeaders([
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }
}
