<?php

namespace Tests\Unit;

use App\Services\OAuth\ClientMetadata;
use App\Services\OAuth\ClientMetadataRules;
use App\Services\OAuth\InvalidClientMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What client metadata each kind of caller may register. How the errors reach an
 * HTTP client is covered by DynamicClientRegistrationTest and OAuthClientsRouteTest.
 */
class ClientMetadataTest extends TestCase
{
    private function parse(array $overrides, ?ClientMetadataRules $rules = null): ClientMetadata
    {
        return ClientMetadata::parse($overrides + [
            'client_name' => 'App',
            'redirect_uris' => ['https://app.example/cb'],
        ], $rules ?? ClientMetadataRules::dynamicRegistration());
    }

    private function assertRefused(string $error, string $field, array $overrides, ?ClientMetadataRules $rules = null): void
    {
        try {
            $this->parse($overrides, $rules);
        } catch (InvalidClientMetadata $e) {
            $this->assertSame([$error, $field], [$e->error, $e->field], $e->getMessage());

            return;
        }

        $this->fail('Accepted: '.json_encode($overrides));
    }

    #[DataProvider('schemesOtherThanHttp')]
    public function test_dynamic_registration_refuses_every_scheme_but_https_and_loopback_http(string $uri): void
    {
        $this->assertRefused('invalid_redirect_uri', 'redirect_uris', ['redirect_uris' => [$uri]]);
        $this->assertRefused('invalid_client_metadata', 'post_logout_redirect_uris', ['post_logout_redirect_uris' => [$uri]]);
    }

    public static function schemesOtherThanHttp(): array
    {
        return [
            'script' => ['javascript:alert(1)'],
            'data' => ['data:text/html;base64,PHNjcmlwdD4='],
            'native app' => ['com.example.app:/oauth/callback'],
            'ftp on loopback' => ['ftp://localhost/cb'],
        ];
    }

    public function test_one_bad_redirect_refuses_the_whole_list(): void
    {
        $this->assertRefused('invalid_redirect_uri', 'redirect_uris', [
            'redirect_uris' => ['https://app.example/cb', 'http://app.example/cb'],
        ]);
    }

    public function test_a_host_that_only_starts_like_loopback_is_not_loopback(): void
    {
        foreach (['http://localhost.evil.example/cb', 'http://127.0.0.1.evil.example/cb'] as $uri) {
            $this->assertRefused('invalid_redirect_uri', 'redirect_uris', ['redirect_uris' => [$uri]]);
        }
    }

    public function test_an_http_or_https_uri_needs_a_host_for_every_caller(): void
    {
        foreach ([ClientMetadataRules::dynamicRegistration(), ClientMetadataRules::teamOwner()] as $rules) {
            foreach (['https:cb', 'http:/cb'] as $uri) {
                $this->assertRefused('invalid_redirect_uri', 'redirect_uris', ['redirect_uris' => [$uri]], $rules);
            }
        }
    }

    public function test_a_team_owner_may_use_native_app_and_plain_http_redirects(): void
    {
        $uris = ['com.example.app:/oauth/callback', 'http://grafana.lan/cb'];

        $this->assertSame($uris, $this->parse(['redirect_uris' => $uris], ClientMetadataRules::teamOwner())->redirectUris);
    }

    public function test_a_team_owner_may_assign_any_known_scope_but_not_the_password_grant(): void
    {
        $rules = ClientMetadataRules::teamOwner();
        $known = array_keys(config('openid.passport.tokens_can'));

        $this->assertSame($known, $this->parse(['scope' => implode(' ', $known)], $rules)->scopes);
        $this->assertSame([], $this->parse([], $rules)->scopes, 'a team owner who names no scope gets none');
        $this->assertRefused('invalid_client_metadata', 'scope', ['scope' => 'openid no-such-scope'], $rules);
        $this->assertRefused('invalid_client_metadata', 'grant_types', ['grant_types' => ['authorization_code', 'password']], $rules);
    }

    #[DataProvider('listFields')]
    public function test_list_fields_must_be_lists_of_strings(string $field, string $item): void
    {
        $this->assertRefused('invalid_client_metadata', $field, [$field => $item]);
        $this->assertRefused('invalid_client_metadata', $field, [$field => ['first' => $item]]);
        $this->assertRefused('invalid_client_metadata', $field, [$field => [$item, 42]]);
        $this->assertRefused('invalid_client_metadata', $field, [$field => [[$item]]]);
    }

    public static function listFields(): array
    {
        return [
            'redirect_uris' => ['redirect_uris', 'https://app.example/cb'],
            'post_logout_redirect_uris' => ['post_logout_redirect_uris', 'https://app.example/'],
            'grant_types' => ['grant_types', 'authorization_code'],
            'response_types' => ['response_types', 'code'],
        ];
    }

    public function test_the_name_is_trimmed_and_limited_to_191_characters(): void
    {
        $longest = str_repeat('é', 191);

        $this->assertSame($longest, $this->parse(['client_name' => " {$longest} "])->name);
        $this->assertRefused('invalid_client_metadata', 'client_name', ['client_name' => $longest.'é']);
    }

    public function test_repeated_values_are_stored_once(): void
    {
        $metadata = $this->parse([
            'redirect_uris' => ['https://a.example/cb', 'https://b.example/cb', 'https://a.example/cb'],
            'grant_types' => ['authorization_code', 'refresh_token', 'authorization_code'],
            'scope' => "openid  email\topenid ",
        ]);

        $this->assertSame('https://a.example/cb,https://b.example/cb', $metadata->redirectColumn());
        $this->assertSame(['authorization_code', 'refresh_token'], $metadata->grantTypes);
        $this->assertSame(['openid', 'email'], $metadata->scopes);
    }
}
