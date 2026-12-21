<?php

namespace App\Models;

use App\Services\OAuth\ClientMetadata;
use Laravel\Passport\Client;

/**
 * An app that signs people in through aut.hair.
 */
class OAuthClient extends Client
{
    protected $casts = [
        'grant_types' => 'array',
        'scopes' => 'array',
        'personal_access_client' => 'bool',
        'password_client' => 'bool',
        'revoked' => 'bool',
        'first_party' => 'bool',
    ];

    protected $hidden = [
        'secret',
        'registration_access_token',
    ];

    /**
     * An administrator can mark an app as our own. Signing in to it then skips the
     * consent screen, which a device without a browser has no way to show.
     */
    public function skipsAuthorization(): bool
    {
        return (bool) $this->first_party;
    }

    /**
     * Registration access tokens are stored as their SHA-256, like a password:
     * the plain value is returned once, when the client is registered.
     */
    public static function hashRegistrationAccessToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Whether the client was registered through RFC 7591. Only that path sets a
     * registration access token, and only revoking the client clears it; a
     * revoked client gets no tokens at all.
     */
    public function isDynamicallyRegistered(): bool
    {
        return $this->registration_access_token !== null;
    }

    public function hasRegistrationAccessToken(string $token): bool
    {
        return is_string($this->registration_access_token)
            && hash_equals($this->registration_access_token, self::hashRegistrationAccessToken($token));
    }

    /**
     * @return list<string>
     */
    public function redirectUris(): array
    {
        return self::splitUris($this->redirect);
    }

    /**
     * @return list<string>
     */
    public function postLogoutRedirectUris(): array
    {
        return self::splitUris($this->post_logout_redirect_uris);
    }

    /**
     * "none" for a public client (no secret). A confidential client uses what it
     * registered, or client_secret_basic, which RFC 7591 §2 makes the default.
     */
    public function tokenEndpointAuthMethod(): string
    {
        if (! $this->confidential()) {
            return ClientMetadata::AUTH_METHOD_NONE;
        }

        return $this->token_endpoint_auth_method ?? 'client_secret_basic';
    }

    /**
     * The client's registered metadata in RFC 7591 §3.2.1 form, without secrets.
     *
     * grant_types and scope are null for a client created with neither set, which
     * Passport treats as allowing every grant and scope.
     */
    public function registrationMetadata(): array
    {
        $metadata = [
            'client_id' => (string) $this->getKey(),
            'client_id_issued_at' => $this->created_at?->getTimestamp(),
            'client_name' => $this->name,
            'redirect_uris' => $this->redirectUris(),
            'grant_types' => is_array($this->grant_types) ? $this->grant_types : null,
            'response_types' => $this->hasGrantType('authorization_code') ? ['code'] : [],
            'scope' => is_array($this->scopes) ? implode(' ', $this->scopes) : null,
            'token_endpoint_auth_method' => $this->tokenEndpointAuthMethod(),
        ];

        if ($this->postLogoutRedirectUris() !== []) {
            $metadata['post_logout_redirect_uris'] = $this->postLogoutRedirectUris();
        }

        if ($this->confidential()) {
            // Secrets issued here do not expire (RFC 7591 §3.2.1: 0 means never).
            $metadata['client_secret_expires_at'] = 0;
        }

        return $metadata;
    }

    /**
     * Split a URI column on commas, the separator Passport reads, and on
     * whitespace, for rows that hold one URI per line. A valid URI contains
     * neither (ClientMetadata refuses both), so saving such a row writes the
     * same URIs back comma-separated.
     *
     * @return list<string>
     */
    private static function splitUris(?string $column): array
    {
        if ($column === null || $column === '') {
            return [];
        }

        return preg_split('/[,\s]+/', $column, -1, PREG_SPLIT_NO_EMPTY);
    }
}
