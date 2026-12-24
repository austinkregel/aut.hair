<?php

namespace App\Actions\OAuth;

use App\Models\OAuthClient;
use App\Services\OAuth\ClientMetadata;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/**
 * The one place an OAuth client is created, changed or revoked from client
 * metadata: RFC 7591/7592 registration, the dashboard and `cros:setup`.
 */
class SaveClient
{
    /**
     * @param  bool  $withRegistrationAccessToken  issue an RFC 7592 registration access token
     */
    public function create(ClientMetadata $metadata, int $teamId, bool $withRegistrationAccessToken): SavedClient
    {
        $registrationAccessToken = $withRegistrationAccessToken ? Str::random(64) : null;

        /** @var OAuthClient $client */
        $client = Passport::client()->forceFill([
            'user_id' => null,
            'team_id' => $teamId,
            'provider' => null,
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
            'first_party' => false,
            'secret' => $metadata->isConfidential() ? Str::random(40) : null,
            'registration_access_token' => $registrationAccessToken === null
                ? null
                : OAuthClient::hashRegistrationAccessToken($registrationAccessToken),
            ...$this->metadataColumns($metadata),
        ]);
        $client->save();

        return new SavedClient($client, $client->plainSecret, $registrationAccessToken);
    }

    /**
     * Replace a client's metadata. A client that becomes confidential gets a new
     * secret; one that becomes public loses its secret.
     *
     * A dynamically registered client whose scopes are narrowed loses every access
     * and refresh token it holds, in the same transaction. The refresh grant
     * reissues a refresh token's own scopes without asking the client which it
     * may hold, so an existing token would keep a scope the client was just
     * denied. Other clients keep their tokens: /oauth/token is not limited to
     * their scopes, so they could ask for a removed scope again.
     */
    public function update(OAuthClient $client, ClientMetadata $metadata): SavedClient
    {
        $newSecret = null;

        if (! $metadata->isConfidential()) {
            $client->secret = null;
        } elseif (! $client->confidential()) {
            $newSecret = Str::random(40);
            $client->secret = $newSecret;
        }

        $redirectChanged = $this->sortedUris($metadata->redirectUris) !== $this->sortedUris($client->redirectUris());
        $scopesNarrowed = $client->isDynamicallyRegistered()
            && $this->narrowsScopes($client->scopes, $metadata->scopes);

        DB::transaction(function () use ($client, $metadata, $redirectChanged, $scopesNarrowed) {
            $client->forceFill([
                ...$this->metadataColumns($metadata),
                'personal_access_client' => false,
                'password_client' => false,
                // Trust is given to the app at the address an administrator saw; moving
                // the client's redirect URIs withdraws it, so the owner cannot send
                // trusted sign-ins to an address nobody approved.
                'first_party' => $client->first_party && ! $redirectChanged,
            ])->save();

            if ($scopesNarrowed) {
                $this->revokeTokens($client);
            }
        });

        return new SavedClient($client, $newSecret, null);
    }

    /**
     * Revoke a client. Its registration access token stops working with it.
     */
    public function revoke(OAuthClient $client): void
    {
        $client->forceFill([
            'revoked' => true,
            'registration_access_token' => null,
        ])->save();
    }

    /**
     * Whether the new scopes leave out any scope the client held. Passport reads
     * a null `scopes` column as every scope, so any list narrows it.
     *
     * @param  list<string>|null  $oldScopes
     * @param  list<string>  $newScopes
     */
    private function narrowsScopes(?array $oldScopes, array $newScopes): bool
    {
        if ($oldScopes === null) {
            return true;
        }

        return array_diff($oldScopes, $newScopes) !== [];
    }

    /**
     * A client's redirect URIs as a set: the stored column's separator and order
     * do not change which addresses an administrator approved.
     *
     * @param  list<string>  $uris
     * @return list<string>
     */
    private function sortedUris(array $uris): array
    {
        $uris = array_values(array_unique($uris));
        sort($uris);

        return $uris;
    }

    private function revokeTokens(OAuthClient $client): void
    {
        $accessTokenIds = Passport::token()->newQuery()
            ->select('id')
            ->where('client_id', $client->getKey());

        Passport::refreshToken()->newQuery()
            ->whereIn('access_token_id', $accessTokenIds)
            ->update(['revoked' => true]);

        Passport::token()->newQuery()
            ->where('client_id', $client->getKey())
            ->update(['revoked' => true]);
    }

    private function metadataColumns(ClientMetadata $metadata): array
    {
        return [
            'name' => $metadata->name,
            'redirect' => $metadata->redirectColumn(),
            'post_logout_redirect_uris' => $metadata->postLogoutRedirectColumn(),
            'grant_types' => $metadata->grantTypes,
            'scopes' => $metadata->scopes,
            'token_endpoint_auth_method' => $metadata->isConfidential() ? $metadata->tokenEndpointAuthMethod : null,
        ];
    }
}
