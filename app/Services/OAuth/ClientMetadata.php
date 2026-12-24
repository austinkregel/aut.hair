<?php

namespace App\Services\OAuth;

/**
 * Validated OAuth 2.0 client metadata (RFC 7591 §2) as aut.hair stores it.
 *
 * Fields aut.hair acts on: client_name, redirect_uris, post_logout_redirect_uris
 * (OpenID Connect RP-Initiated Logout), grant_types, response_types, scope and
 * token_endpoint_auth_method. Other RFC 7591 fields (logo_uri, contacts,
 * software_id, ...) are ignored, as §2 allows; they are not echoed back, which
 * tells the client they were not registered.
 *
 * Parsing has replace semantics: a field that is omitted takes its default.
 * That is what RFC 7592 §2.2 asks of an update, and the dashboard sends every
 * field it shows.
 */
final class ClientMetadata
{
    public const AUTH_METHOD_NONE = 'none';

    public const AUTH_METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param  list<string>  $redirectUris
     * @param  list<string>  $postLogoutRedirectUris
     * @param  list<string>  $grantTypes
     * @param  list<string>  $scopes
     */
    private function __construct(
        public readonly string $name,
        public readonly array $redirectUris,
        public readonly array $postLogoutRedirectUris,
        public readonly array $grantTypes,
        public readonly array $scopes,
        public readonly string $tokenEndpointAuthMethod,
    ) {}

    /**
     * @throws InvalidClientMetadata
     */
    public static function parse(array $input, ClientMetadataRules $rules): self
    {
        $grantTypes = self::grantTypes($input, $rules);
        self::checkResponseTypes($input, $grantTypes);

        $redirectUris = self::uris($input, 'redirect_uris', $rules, redirect: true);
        if ($redirectUris === [] && in_array('authorization_code', $grantTypes, true)) {
            throw InvalidClientMetadata::redirectUri(
                'redirect_uris',
                'At least one redirect URI is required for the authorization_code grant.'
            );
        }

        $name = self::name($input, $redirectUris);

        $authMethod = self::authMethod($input);
        if ($authMethod === self::AUTH_METHOD_NONE && in_array('client_credentials', $grantTypes, true)) {
            throw InvalidClientMetadata::metadata(
                'token_endpoint_auth_method',
                'The client_credentials grant needs a client secret; token_endpoint_auth_method cannot be "none".'
            );
        }

        return new self(
            name: $name,
            redirectUris: $redirectUris,
            postLogoutRedirectUris: self::uris($input, 'post_logout_redirect_uris', $rules, redirect: false),
            grantTypes: $grantTypes,
            scopes: self::scopes($input, $rules),
            tokenEndpointAuthMethod: $authMethod,
        );
    }

    public function isConfidential(): bool
    {
        return $this->tokenEndpointAuthMethod !== self::AUTH_METHOD_NONE;
    }

    /**
     * The redirect URIs as Passport stores them: it splits the column on commas.
     */
    public function redirectColumn(): string
    {
        return implode(',', $this->redirectUris);
    }

    public function postLogoutRedirectColumn(): ?string
    {
        return $this->postLogoutRedirectUris === [] ? null : implode(',', $this->postLogoutRedirectUris);
    }

    /**
     * client_name is optional (RFC 7591 §2). Without one, the client is named after
     * the host of its first redirect URI, e.g. "grafana.example.com".
     *
     * @param  list<string>  $redirectUris
     */
    private static function name(array $input, array $redirectUris): string
    {
        $name = $input['client_name'] ?? null;

        if ($name !== null && ! is_string($name)) {
            throw InvalidClientMetadata::metadata('client_name', 'client_name must be a string.');
        }

        if ($name === null || trim($name) === '') {
            $host = $redirectUris === [] ? null : parse_url($redirectUris[0], PHP_URL_HOST);

            if (! is_string($host) || $host === '') {
                throw InvalidClientMetadata::metadata(
                    'client_name',
                    'client_name is required when the first redirect URI has no host to name the client after.'
                );
            }

            $name = strtolower($host);
        }

        if (mb_strlen(trim($name)) > 191) {
            throw InvalidClientMetadata::metadata('client_name', 'client_name may not be longer than 191 characters.');
        }

        return trim($name);
    }

    /**
     * @return list<string>
     */
    private static function grantTypes(array $input, ClientMetadataRules $rules): array
    {
        $grantTypes = self::stringList($input, 'grant_types', ['authorization_code']);

        foreach ($grantTypes as $grantType) {
            if (! in_array($grantType, $rules->grantTypes, true)) {
                throw InvalidClientMetadata::metadata(
                    'grant_types',
                    "Grant type \"{$grantType}\" is not allowed. Allowed: ".implode(', ', $rules->grantTypes).'.'
                );
            }
        }

        return $grantTypes;
    }

    /**
     * response_types are not stored: aut.hair supports only `code`, and a client
     * has it exactly when it has the authorization_code grant (RFC 7591 §2.1).
     *
     * @param  list<string>  $grantTypes
     */
    private static function checkResponseTypes(array $input, array $grantTypes): void
    {
        if (! array_key_exists('response_types', $input)) {
            return;
        }

        $responseTypes = self::stringList($input, 'response_types', []);

        foreach ($responseTypes as $responseType) {
            if ($responseType !== 'code') {
                throw InvalidClientMetadata::metadata(
                    'response_types',
                    "Response type \"{$responseType}\" is not supported. Only \"code\" is."
                );
            }
        }

        if (in_array('code', $responseTypes, true) !== in_array('authorization_code', $grantTypes, true)) {
            throw InvalidClientMetadata::metadata(
                'response_types',
                'response_types must include "code" exactly when grant_types includes "authorization_code".'
            );
        }
    }

    /**
     * @return list<string>
     */
    private static function scopes(array $input, ClientMetadataRules $rules): array
    {
        if (! array_key_exists('scope', $input) || $input['scope'] === null) {
            return $rules->defaultScopes;
        }

        if (! is_string($input['scope'])) {
            throw InvalidClientMetadata::metadata('scope', 'scope must be a space-separated string.');
        }

        $scopes = array_values(array_unique(preg_split('/\s+/', trim($input['scope']), -1, PREG_SPLIT_NO_EMPTY)));

        foreach ($scopes as $scope) {
            if (! in_array($scope, $rules->scopes, true)) {
                throw InvalidClientMetadata::metadata('scope', "Scope \"{$scope}\" is not allowed.");
            }
        }

        return $scopes;
    }

    private static function authMethod(array $input): string
    {
        $method = $input['token_endpoint_auth_method'] ?? 'client_secret_basic';

        if (! is_string($method) || ! in_array($method, self::AUTH_METHODS, true)) {
            throw InvalidClientMetadata::metadata(
                'token_endpoint_auth_method',
                'token_endpoint_auth_method must be one of: '.implode(', ', self::AUTH_METHODS).'.'
            );
        }

        return $method;
    }

    /**
     * @return list<string>
     */
    private static function uris(array $input, string $field, ClientMetadataRules $rules, bool $redirect): array
    {
        $fail = fn (string $description) => $redirect
            ? InvalidClientMetadata::redirectUri($field, $description)
            : InvalidClientMetadata::metadata($field, $description);

        $uris = [];
        foreach (self::stringList($input, $field, []) as $uri) {
            // Browsers drop tabs, newlines and leading or trailing spaces and control
            // characters from a URL, and read a backslash as a slash, so such a URI
            // can reach a different host than the one parse_url sees here.
            if (preg_match('/[\x00-\x20\x7F\\\\]/', $uri) === 1) {
                throw $fail('"'.addcslashes($uri, "\0..\37\177").'" must not contain whitespace, control characters or a backslash.');
            }

            $parts = parse_url($uri);

            if ($uri === '' || $parts === false || empty($parts['scheme'])) {
                throw $fail("\"{$uri}\" is not an absolute URI.");
            }

            if (isset($parts['user']) || isset($parts['pass'])) {
                throw $fail("\"{$uri}\" must not contain a user name or password.");
            }

            if (array_key_exists('fragment', $parts) || str_contains($uri, '#')) {
                throw $fail("\"{$uri}\" must not contain a fragment.");
            }

            // Passport keeps a client's redirect URIs in one column split on commas.
            if (str_contains($uri, ',')) {
                throw $fail("\"{$uri}\" must not contain a comma.");
            }

            $scheme = strtolower($parts['scheme']);
            $host = strtolower($parts['host'] ?? '');

            if (in_array($scheme, ['http', 'https'], true) && $host === '') {
                throw $fail("\"{$uri}\" has no host.");
            }

            if ($rules->secureRedirectsOnly
                && $scheme !== 'https'
                && ! ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true))) {
                throw $fail("\"{$uri}\" must use https (plain http is allowed only for localhost, 127.0.0.1 or [::1]).");
            }

            $uris[] = $uri;
        }

        return array_values(array_unique($uris));
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    private static function stringList(array $input, string $field, array $default): array
    {
        if (! array_key_exists($field, $input) || $input[$field] === null) {
            return $default;
        }

        $value = $input[$field];

        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidClientMetadata::metadata($field, "{$field} must be an array of strings.");
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw InvalidClientMetadata::metadata($field, "{$field} must be an array of strings.");
            }
        }

        return array_values(array_unique($value));
    }
}
