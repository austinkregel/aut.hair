<?php

namespace App\Actions\OAuth;

use App\Models\OAuthClient;
use App\Services\OAuth\ClientMetadata;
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

        $redirectChanged = $metadata->redirectColumn() !== $client->redirect;

        $client->forceFill([
            ...$this->metadataColumns($metadata),
            'personal_access_client' => false,
            'password_client' => false,
            // An administrator trusted the app at its old address. Without this, the
            // client's owner could point it elsewhere and receive sign-ins nobody agreed to.
            'first_party' => $client->first_party && ! $redirectChanged,
        ])->save();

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
