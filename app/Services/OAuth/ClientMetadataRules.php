<?php

namespace App\Services\OAuth;

/**
 * What a given kind of caller may register for a client.
 *
 * A team owner in the dashboard (and the `cros:setup` command) may give their
 * own team's client any scope aut.hair knows. A client registering another
 * client through RFC 7591 gets only sign-in scopes, so holding the
 * `client-registration` scope can never be turned into `forward-auth`, `sync`,
 * GAIA or `client-registration` itself.
 */
final class ClientMetadataRules
{
    /** Scopes a dynamically registered client gets when it names none. */
    public const DYNAMIC_REGISTRATION_DEFAULT_SCOPES = ['openid', 'name', 'profile', 'email', 'address'];

    /** Scopes a dynamically registered client may hold. */
    public const DYNAMIC_REGISTRATION_SCOPES = [...self::DYNAMIC_REGISTRATION_DEFAULT_SCOPES, 'offline_access'];

    /** Grants a dynamically registered client may use. Never `password`. */
    public const DYNAMIC_REGISTRATION_GRANT_TYPES = ['authorization_code', 'refresh_token', 'client_credentials'];

    /**
     * Grants a team owner may pick in the dashboard. `device_code` is offered by
     * the dashboard's "Device / TV" profile.
     */
    public const TEAM_OWNER_GRANT_TYPES = ['authorization_code', 'refresh_token', 'client_credentials', 'device_code'];

    /**
     * @param  list<string>  $scopes  scopes this caller may assign
     * @param  list<string>  $grantTypes  grant types this caller may assign
     * @param  list<string>  $defaultScopes  registered when the request names none
     * @param  bool  $secureRedirectsOnly  redirect URIs must be https, or http on a loopback host
     */
    public function __construct(
        public readonly array $scopes,
        public readonly array $grantTypes,
        public readonly array $defaultScopes,
        public readonly bool $secureRedirectsOnly,
    ) {}

    public static function dynamicRegistration(): self
    {
        return new self(
            scopes: self::DYNAMIC_REGISTRATION_SCOPES,
            grantTypes: self::DYNAMIC_REGISTRATION_GRANT_TYPES,
            defaultScopes: self::DYNAMIC_REGISTRATION_DEFAULT_SCOPES,
            secureRedirectsOnly: true,
        );
    }

    public static function teamOwner(): self
    {
        return new self(
            scopes: array_keys(config('openid.passport.tokens_can', [])),
            grantTypes: self::TEAM_OWNER_GRANT_TYPES,
            defaultScopes: [],
            secureRedirectsOnly: false,
        );
    }
}
