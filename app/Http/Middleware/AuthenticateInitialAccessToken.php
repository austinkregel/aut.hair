<?php

namespace App\Http\Middleware;

use App\Http\Responses\OAuthErrorResponse;
use App\Models\OAuthClient;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\TokenRepository;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the RFC 7591 registration endpoint with an initial access token (§3).
 *
 * The initial access token is an ordinary aut.hair access token that:
 *   - was issued through client_credentials (it names a client, not a user);
 *   - carries the `client-registration` scope;
 *   - belongs to a non-revoked client that a team owns and that was itself
 *     given the `client-registration` scope. /oauth/token issues a client
 *     created in the dashboard any scope it asks for, so the token's scope
 *     alone does not show that anyone chose to let the client register apps.
 *
 * The registering client is put on the request as `registering_client`; the
 * clients it registers belong to its team. Revoked and blacklisted tokens are
 * turned away by `oidc.blacklist`, which runs first.
 */
class AuthenticateInitialAccessToken
{
    public const SCOPE = 'client-registration';

    public function __construct(
        private readonly ResourceServer $server,
        private readonly TokenRepository $tokens,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $psr = (new PsrHttpFactory(new Psr17Factory, new Psr17Factory, new Psr17Factory, new Psr17Factory))
            ->createRequest($request);

        try {
            $psr = $this->server->validateAuthenticatedRequest($psr);
        } catch (OAuthServerException $e) {
            return OAuthErrorResponse::bearer(401, 'invalid_token', 'An initial access token is required.');
        }

        $token = $this->tokens->find($psr->getAttribute('oauth_access_token_id'));

        if (! $token || $token->revoked) {
            return OAuthErrorResponse::bearer(401, 'invalid_token', 'The initial access token is not valid.');
        }

        if ($token->user_id !== null) {
            return OAuthErrorResponse::bearer(
                401,
                'invalid_token',
                'The initial access token must be a client_credentials token, not one issued to a user.'
            );
        }

        if (! in_array(self::SCOPE, (array) $token->scopes, true)) {
            return OAuthErrorResponse::bearer(
                403,
                'insufficient_scope',
                'The initial access token must carry the "'.self::SCOPE.'" scope.'
            );
        }

        $client = OAuthClient::query()->whereKey($token->client_id)->where('revoked', false)->first();

        if (! $client) {
            return OAuthErrorResponse::bearer(401, 'invalid_token', 'The client holding this token is revoked.');
        }

        if (! is_array($client->scopes) || ! in_array(self::SCOPE, $client->scopes, true)) {
            return OAuthErrorResponse::bearer(
                403,
                'insufficient_scope',
                'The client holding this token was not given the "'.self::SCOPE.'" scope.'
            );
        }

        if (! $client->team_id) {
            return OAuthErrorResponse::bearer(
                403,
                'insufficient_scope',
                'The client holding this token belongs to no team, so there is no team to own the clients it registers.'
            );
        }

        $request->attributes->set('registering_client', $client);

        return $next($request);
    }
}
