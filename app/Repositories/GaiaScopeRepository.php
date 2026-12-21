<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\OAuthClient;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use OpenIDConnect\Entities\ScopeEntity;
use OpenIDConnect\Repositories\ScopeRepository as BaseScopeRepository;

/**
 * Scope repository that recognizes the GAIA scopes openFyde/ChromeOS requests
 * (e.g. https://www.googleapis.com/auth/chromesync, .../OAuthLogin) on top of
 * the standard OIDC scopes.
 *
 * The vendor ScopeRepository hardcodes only {openid, profile, email, phone,
 * address} and ignores config, so any GAIA scope is rejected as "invalid scope"
 * at grant time — which would break both our sign-in code mint and Chromium's
 * own chromesync token requests. We instead accept anything registered in
 * config('openid.passport.tokens_can'), which is where the GAIA scopes are
 * declared (see config/openid.php). Wired in via config('openid.repositories.scope').
 */
class GaiaScopeRepository extends BaseScopeRepository
{
    public function getScopeEntityByIdentifier($identifier)
    {
        $allowed = array_merge(
            ['openid', 'profile', 'email', 'phone', 'address'],
            array_keys((array) config('openid.passport.tokens_can', []))
        );

        if (! in_array($identifier, $allowed, true)) {
            return null;
        }

        $scope = new ScopeEntity();
        $scope->setIdentifier($identifier);

        return $scope;
    }

    /**
     * Every grant passes through here before a token is issued.
     *
     * A client registered through RFC 7591 gets only the scopes it registered,
     * which ClientMetadataRules limits to sign-in scopes; asking for any other
     * scope is refused with invalid_scope. Without this, a registered client
     * could ask for forward-auth or client-registration here and get it.
     *
     * Other clients are not limited by their `scopes` column, as before: a
     * client created in the dashboard without picking scopes holds [] and still
     * signs people in.
     */
    public function finalizeScopes(
        array $scopes,
        $grantType,
        ClientEntityInterface $clientEntity,
        $userIdentifier = null
    ) {
        $scopes = parent::finalizeScopes($scopes, $grantType, $clientEntity, $userIdentifier);

        $client = OAuthClient::query()->whereKey($clientEntity->getIdentifier())->first();

        if ($client?->isDynamicallyRegistered()) {
            foreach ($scopes as $scope) {
                if (! $client->hasScope($scope->getIdentifier())) {
                    throw OAuthServerException::invalidScope($scope->getIdentifier());
                }
            }
        }

        return $scopes;
    }
}
