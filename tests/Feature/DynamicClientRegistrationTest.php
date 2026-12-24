<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\OAuthClient;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * OAuth 2.0 Dynamic Client Registration (RFC 7591) and client management
 * (RFC 7592), driven the way a deploy tool such as homelab-in-a-box does it:
 * discover the endpoint, register with an initial access token, then read,
 * update and delete with the registration access token.
 */
class DynamicClientRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private OAuthClient $deployClient;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'passport.public_key' => base_path('tests/Feature/test-public.key'),
            'passport.private_key' => base_path('tests/Feature/test-private.key'),
        ]);

        $this->owner = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);
        $this->team = $this->owner->ownedTeams()->first();
        $this->deployClient = $this->machineClient(['client-registration', 'openid']);
    }

    private function machineClient(array $scopes, ?int $teamId = null): OAuthClient
    {
        /** @var OAuthClient $client */
        $client = app(ClientRepository::class)->create(null, 'Deploy machine', '');
        $client->forceFill([
            'team_id' => $teamId ?? $this->team->id,
            'grant_types' => ['client_credentials'],
            'scopes' => $scopes,
        ])->save();

        return $client;
    }

    private function clientCredentialsToken(OAuthClient $client, string $scope): string
    {
        $response = $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $client->secret,
            'scope' => $scope,
        ])->assertOk();

        return $response->json('access_token');
    }

    private function initialAccessToken(): string
    {
        return $this->clientCredentialsToken($this->deployClient, 'client-registration');
    }

    private function register(array $metadata, ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->initialAccessToken())
            ->postJson(route('oauth.register'), $metadata);
    }

    /**
     * The owner signs in through the client (authorization code with PKCE) and
     * approves; returns the response to the code exchange at /oauth/token.
     */
    private function signIn(string $clientId, string $secret, string $redirect, string $scope): TestResponse
    {
        $verifier = str_repeat('v', 64);
        $authorize = [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'scope' => $scope,
            'state' => 'abc',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];

        $this->actingAs($this->owner)->get('/oauth/authorize?'.http_build_query($authorize))->assertOk();

        $approve = $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post('/oauth/authorize', $authorize + ['approve' => 'Approve'])
            ->assertRedirect();
        parse_str(parse_url($approve->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query, 'approving must redirect back with a code');

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $secret,
            'redirect_uri' => $redirect,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ]);
    }

    private function webApp(array $overrides = []): array
    {
        return $overrides + [
            'client_name' => 'Grafana',
            'redirect_uris' => ['https://grafana.home.example/login/generic_oauth'],
            'post_logout_redirect_uris' => ['https://grafana.home.example/'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'scope' => 'openid profile email',
            'token_endpoint_auth_method' => 'client_secret_basic',
        ];
    }

    public function test_discovery_advertises_the_registration_endpoint(): void
    {
        $this->getJson(route('well-known'))
            ->assertOk()
            ->assertJsonPath('registration_endpoint', route('oauth.register'));
    }

    public function test_a_deploy_tool_registers_reads_updates_and_deletes_a_client(): void
    {
        // Register (RFC 7591 §3.1).
        $registered = $this->register($this->webApp())
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('client_name', 'Grafana')
            ->assertJsonPath('redirect_uris', ['https://grafana.home.example/login/generic_oauth'])
            ->assertJsonPath('post_logout_redirect_uris', ['https://grafana.home.example/'])
            ->assertJsonPath('grant_types', ['authorization_code', 'refresh_token'])
            ->assertJsonPath('response_types', ['code'])
            ->assertJsonPath('scope', 'openid profile email')
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic')
            ->assertJsonPath('client_secret_expires_at', 0);

        $clientId = $registered->json('client_id');
        $secret = $registered->json('client_secret');
        $registrationToken = $registered->json('registration_access_token');
        $configurationUri = $registered->json('registration_client_uri');

        $this->assertIsString($clientId);
        $this->assertNotEmpty($secret);
        $this->assertNotEmpty($registrationToken);
        $this->assertIsInt($registered->json('client_id_issued_at'));
        $this->assertSame(route('oauth.register.show', ['client_id' => $clientId]), $configurationUri);

        // Owned by the deploy client's team, never trusted, token stored only as a hash.
        $client = OAuthClient::findOrFail($clientId);
        $this->assertSame($this->team->id, (int) $client->team_id);
        $this->assertFalse($client->first_party);
        $this->assertSame($secret, $client->secret);
        $this->assertNotSame($registrationToken, $client->registration_access_token);
        $this->assertSame(hash('sha256', $registrationToken), $client->registration_access_token);

        // The team's members can sign in through it.
        $this->actingAs($this->owner)
            ->get('/oauth/authorize?'.http_build_query([
                'response_type' => 'code',
                'client_id' => $clientId,
                'redirect_uri' => 'https://grafana.home.example/login/generic_oauth',
                'scope' => 'openid profile email',
                'state' => 'abc',
            ]))
            ->assertOk();

        // Read (RFC 7592 §2.1).
        $this->withToken($registrationToken)->getJson($configurationUri)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('client_id', $clientId)
            ->assertJsonPath('client_name', 'Grafana')
            ->assertJsonPath('registration_access_token', $registrationToken)
            ->assertJsonPath('registration_client_uri', $configurationUri)
            ->assertJsonMissingPath('client_secret');

        // Update (RFC 7592 §2.2): full replacement; the secret may be echoed back.
        $this->withToken($registrationToken)->putJson($configurationUri, $this->webApp([
            'client_id' => $clientId,
            'client_secret' => $secret,
            'client_name' => 'Grafana (renamed)',
            'redirect_uris' => ['https://grafana2.home.example/login/generic_oauth'],
        ]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('client_name', 'Grafana (renamed)')
            ->assertJsonPath('redirect_uris', ['https://grafana2.home.example/login/generic_oauth'])
            ->assertJsonPath('registration_access_token', $registrationToken)
            ->assertJsonMissingPath('client_secret');

        $this->assertSame('https://grafana2.home.example/login/generic_oauth', $client->refresh()->redirect);
        $this->assertSame($secret, $client->secret, 'an update must not rotate the secret');

        // Delete (RFC 7592 §2.3).
        $this->withToken($registrationToken)->deleteJson($configurationUri)->assertNoContent();

        $this->assertTrue($client->refresh()->revoked);
        $this->withToken($registrationToken)->getJson($configurationUri)->assertUnauthorized();
        $this->withToken($registrationToken)->deleteJson($configurationUri)->assertUnauthorized();
    }

    public function test_a_registered_machine_client_gets_tokens_until_it_is_deleted(): void
    {
        $registered = $this->register([
            'client_name' => 'Backup job',
            'grant_types' => ['client_credentials'],
            'scope' => 'openid',
        ])->assertCreated()->assertJsonPath('redirect_uris', [])->assertJsonPath('response_types', []);

        $tokenRequest = [
            'grant_type' => 'client_credentials',
            'client_id' => $registered->json('client_id'),
            'client_secret' => $registered->json('client_secret'),
            'scope' => 'openid',
        ];

        $accessToken = $this->post('/oauth/token', $tokenRequest)->assertOk()->json('access_token');

        $this->withToken($registered->json('registration_access_token'))
            ->deleteJson($registered->json('registration_client_uri'))
            ->assertNoContent();

        $this->post('/oauth/token', $tokenRequest)->assertUnauthorized();

        // Revoking a client does not revoke tokens it already holds, and
        // client-credentials endpoints check only the token, so they accept it
        // until it expires.
        $this->withToken($accessToken)->getJson(route('oidc.machine_info'))->assertOk();
    }

    /**
     * An initial access token from the token endpoint and one from the
     * dashboard's machine tokens both last an hour.
     */
    public function test_the_initial_access_token_expires_after_an_hour(): void
    {
        $fromTokenEndpoint = $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $this->deployClient->id,
            'client_secret' => $this->deployClient->secret,
            'scope' => 'client-registration',
        ])->assertOk();

        $fromDashboard = $this->actingAs($this->owner)->postJson('/oauth/machine-tokens/generate', [
            'client_id' => (string) $this->deployClient->id,
            'scopes' => ['client-registration'],
        ])->assertOk();

        // expires_in counts down from the moment of issue, so it can already be 3599.
        $this->assertEqualsWithDelta(3600, $fromTokenEndpoint->json('expires_in'), 10);
        $this->assertEqualsWithDelta(3600, $fromDashboard->json('expires_in'), 10);
    }

    /**
     * A registered client holds only the scopes it was registered with, at the
     * token endpoint too.
     */
    public function test_a_registered_machine_client_is_refused_scopes_it_was_not_registered_with(): void
    {
        $registered = $this->register([
            'client_name' => 'Backup job',
            'grant_types' => ['client_credentials'],
            'scope' => 'openid',
        ])->assertCreated();

        $tokenRequest = fn (string $scope) => $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $registered->json('client_id'),
            'client_secret' => $registered->json('client_secret'),
            'scope' => $scope,
        ]);

        foreach (['forward-auth', 'client-registration', 'sync', 'openid forward-auth'] as $scope) {
            $tokenRequest($scope)->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        }

        $tokenRequest('openid')->assertOk();
    }

    /**
     * The same limit on the sign-in path: a user approving a scope the client was
     * not registered with does not get the client a token carrying it.
     */
    public function test_a_registered_sign_in_client_cannot_exchange_a_code_for_scopes_it_was_not_registered_with(): void
    {
        $registered = $this->register($this->webApp(['scope' => 'openid profile']))->assertCreated();
        $redirect = 'https://grafana.home.example/login/generic_oauth';

        $this->signIn($registered->json('client_id'), $registered->json('client_secret'), $redirect, 'openid profile forward-auth')
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_scope');

        $this->signIn($registered->json('client_id'), $registered->json('client_secret'), $redirect, 'openid profile')
            ->assertOk();
    }

    /**
     * Clients created in the dashboard or by Passport get every scope they ask
     * for, whatever their `scopes` column holds.
     */
    public function test_clients_not_dynamically_registered_are_not_limited_to_their_scopes(): void
    {
        foreach ([null, [], ['openid']] as $scopes) {
            $client = $this->machineClient(['openid']);
            $client->forceFill(['scopes' => $scopes])->save();

            $this->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $client->id,
                'client_secret' => $client->secret,
                'scope' => 'openid forward-auth',
            ])->assertOk();
        }

        $redirect = 'https://app.example/cb';
        /** @var OAuthClient $signIn */
        $signIn = app(ClientRepository::class)->create(null, 'Dashboard app', $redirect);
        $signIn->forceFill([
            'team_id' => $this->team->id,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scopes' => [],
        ])->save();

        $this->signIn((string) $signIn->id, $signIn->secret, $redirect, 'openid profile email')->assertOk();
    }

    public function test_a_public_client_has_no_secret(): void
    {
        $this->register($this->webApp(['token_endpoint_auth_method' => 'none']))
            ->assertCreated()
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonMissingPath('client_secret')
            ->assertJsonMissingPath('client_secret_expires_at');
    }

    public function test_omitted_metadata_takes_rfc_7591_defaults(): void
    {
        $this->register([
            'client_name' => 'Minimal',
            'redirect_uris' => ['https://minimal.example/cb'],
        ])
            ->assertCreated()
            ->assertJsonPath('grant_types', ['authorization_code'])
            ->assertJsonPath('response_types', ['code'])
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic')
            ->assertJsonPath('scope', 'openid name profile email address');
    }

    public function test_a_client_without_a_name_is_named_after_its_first_redirect_host(): void
    {
        $this->register([
            'redirect_uris' => ['https://Grafana.Home.Example/login/generic_oauth', 'https://other.example/cb'],
        ])
            ->assertCreated()
            ->assertJsonPath('client_name', 'grafana.home.example');

        $this->register($this->webApp(['client_name' => '  ']))
            ->assertCreated()
            ->assertJsonPath('client_name', 'grafana.home.example');
    }

    public function test_offline_access_can_be_registered_and_requested_at_sign_in(): void
    {
        $this->getJson(route('well-known'))->assertOk()->assertJsonFragment(['offline_access']);

        $registered = $this->register($this->webApp(['scope' => 'openid profile offline_access']))
            ->assertCreated()
            ->assertJsonPath('scope', 'openid profile offline_access');

        $clientId = $registered->json('client_id');

        $tokens = $this->signIn(
            $clientId,
            $registered->json('client_secret'),
            'https://grafana.home.example/login/generic_oauth',
            'openid profile offline_access',
        )->assertOk()->assertJsonStructure(['access_token', 'refresh_token', 'id_token']);

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $registered->json('client_secret'),
            'refresh_token' => $tokens->json('refresh_token'),
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_client_secret_post_is_kept_as_registered(): void
    {
        $this->register($this->webApp(['token_endpoint_auth_method' => 'client_secret_post']))
            ->assertCreated()
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_post');
    }

    public function test_plain_http_redirects_are_allowed_only_on_loopback(): void
    {
        foreach (['http://localhost:3000/cb', 'http://127.0.0.1/cb', 'http://[::1]:8080/cb'] as $uri) {
            $this->register($this->webApp(['redirect_uris' => [$uri]]))->assertCreated();
        }

        $this->register($this->webApp(['redirect_uris' => ['http://grafana.lan/cb']]))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    #[DataProvider('invalidMetadata')]
    public function test_invalid_metadata_is_rejected_with_an_rfc_7591_error(array $overrides, string $error): void
    {
        $before = OAuthClient::count();

        $response = $this->register($this->webApp($overrides))
            ->assertStatus(400)
            ->assertJsonPath('error', $error)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertNotEmpty($response->json('error_description'));
        $this->assertSame($before, OAuthClient::count(), 'a rejected registration must not create a client');
    }

    public static function invalidMetadata(): array
    {
        return [
            'redirect with a fragment' => [['redirect_uris' => ['https://app.example/cb#x']], 'invalid_redirect_uri'],
            'relative redirect' => [['redirect_uris' => ['/cb']], 'invalid_redirect_uri'],
            'redirect with a comma' => [['redirect_uris' => ['https://app.example/cb?a=1,2']], 'invalid_redirect_uri'],
            'redirect with a backslash before userinfo' => [['redirect_uris' => ['http://evil.example\\@localhost/cb']], 'invalid_redirect_uri'],
            'redirect with a user' => [['redirect_uris' => ['https://user@good.example/cb']], 'invalid_redirect_uri'],
            'redirect with a user and password' => [['redirect_uris' => ['https://user:secret@good.example/cb']], 'invalid_redirect_uri'],
            'redirect with a tab' => [['redirect_uris' => ["https://app.example/c\tb"]], 'invalid_redirect_uri'],
            'redirect with a newline in the host' => [['redirect_uris' => ["https://app.exa\nmple/cb"]], 'invalid_redirect_uri'],
            'two redirects joined by a newline' => [['redirect_uris' => ["https://a.example/cb\nhttps://b.example/cb"]], 'invalid_redirect_uri'],
            'redirect with a space' => [['redirect_uris' => ['https://app.example/c b']], 'invalid_redirect_uri'],
            'redirect with a control character' => [['redirect_uris' => ["https://app.example/c\x01b"]], 'invalid_redirect_uri'],
            'post-logout redirect with a user' => [['post_logout_redirect_uris' => ['https://user@good.example/']], 'invalid_client_metadata'],
            'no redirect for the code grant' => [['redirect_uris' => []], 'invalid_redirect_uri'],
            'client_name that is not a string' => [['client_name' => 42], 'invalid_client_metadata'],
            'no client_name and no redirect to name it after' => [['client_name' => null, 'grant_types' => ['client_credentials'], 'response_types' => [], 'redirect_uris' => []], 'invalid_client_metadata'],
            'password grant' => [['grant_types' => ['password']], 'invalid_client_metadata'],
            'implicit response type' => [['response_types' => ['token']], 'invalid_client_metadata'],
            'code response without the code grant' => [['grant_types' => ['client_credentials'], 'response_types' => ['code']], 'invalid_client_metadata'],
            'privileged forward-auth scope' => [['scope' => 'openid forward-auth'], 'invalid_client_metadata'],
            'privileged client-registration scope' => [['scope' => 'client-registration'], 'invalid_client_metadata'],
            'sync scope' => [['scope' => 'openid sync'], 'invalid_client_metadata'],
            'unknown auth method' => [['token_endpoint_auth_method' => 'private_key_jwt'], 'invalid_client_metadata'],
            'public client with client_credentials' => [['token_endpoint_auth_method' => 'none', 'grant_types' => ['client_credentials'], 'response_types' => []], 'invalid_client_metadata'],
            'scope that is not a string' => [['scope' => ['openid']], 'invalid_client_metadata'],
        ];
    }

    public function test_registration_requires_an_initial_access_token(): void
    {
        $this->postJson(route('oauth.register'), $this->webApp())
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token')
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token", error_description="An initial access token is required."');

        $this->withToken('not-a-token')->postJson(route('oauth.register'), $this->webApp())
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token');

        $this->assertSame(1, OAuthClient::count());
    }

    public function test_a_token_without_the_registration_scope_is_refused(): void
    {
        $token = $this->clientCredentialsToken($this->deployClient, 'openid');

        $this->register($this->webApp(), $token)
            ->assertForbidden()
            ->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_a_token_issued_to_a_user_is_refused(): void
    {
        app(ClientRepository::class)->createPersonalAccessClient(null, 'Personal', 'http://localhost');
        $token = $this->owner->createToken('cli', ['client-registration'])->token->accessToken;

        $this->register($this->webApp(), $token)
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token')
            ->assertJsonPath('error_description', 'The initial access token must be a client_credentials token, not one issued to a user.');
    }

    public function test_a_revoked_initial_access_token_is_refused(): void
    {
        $token = $this->initialAccessToken();
        $this->deployClient->tokens()->update(['revoked' => true]);

        $this->register($this->webApp(), $token)->assertUnauthorized();
    }

    public function test_a_token_of_a_revoked_deploy_client_is_refused(): void
    {
        $token = $this->initialAccessToken();
        $this->deployClient->forceFill(['revoked' => true])->save();

        $this->register($this->webApp(), $token)->assertUnauthorized();
    }

    public function test_a_deploy_client_without_a_team_is_refused(): void
    {
        $token = $this->initialAccessToken();
        $this->deployClient->forceFill(['team_id' => null])->save();

        $this->register($this->webApp(), $token)
            ->assertForbidden()
            ->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_clients_belong_to_the_registering_clients_team_whatever_the_request_says(): void
    {
        $otherTeam = Team::factory()->create();

        $registered = $this->register($this->webApp(['team_id' => $otherTeam->id]))->assertCreated();

        $this->assertSame($this->team->id, (int) OAuthClient::find($registered->json('client_id'))->team_id);
    }

    public function test_a_registration_access_token_only_works_for_its_own_client(): void
    {
        $first = $this->register($this->webApp())->assertCreated();
        $second = $this->register($this->webApp(['client_name' => 'Second']))->assertCreated();

        $this->withToken($first->json('registration_access_token'))
            ->getJson($second->json('registration_client_uri'))
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token')
            ->assertHeader('WWW-Authenticate');

        $this->withToken($first->json('registration_access_token'))
            ->deleteJson($second->json('registration_client_uri'))
            ->assertUnauthorized();
        $this->assertFalse(OAuthClient::find($second->json('client_id'))->revoked);

        $this->withToken(Str::random(64))->getJson($first->json('registration_client_uri'))->assertUnauthorized();
        $this->getJson($first->json('registration_client_uri'))->assertUnauthorized();
    }

    public function test_the_initial_access_token_cannot_manage_registered_clients(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();

        $this->withToken($this->initialAccessToken())
            ->deleteJson($registered->json('registration_client_uri'))
            ->assertUnauthorized();
    }

    public function test_clients_created_outside_dynamic_registration_have_no_configuration_endpoint(): void
    {
        $registrationToken = $this->register($this->webApp())->assertCreated()->json('registration_access_token');
        $dashboardClientUri = route('oauth.register.show', ['client_id' => $this->deployClient->id]);

        $this->withToken($registrationToken)->getJson($dashboardClientUri)
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token');

        $this->withToken($registrationToken)
            ->putJson($dashboardClientUri, $this->webApp(['client_id' => (string) $this->deployClient->id]))
            ->assertUnauthorized();

        $this->withToken($registrationToken)->deleteJson($dashboardClientUri)->assertUnauthorized();

        $this->deployClient->refresh();
        $this->assertFalse($this->deployClient->revoked);
        $this->assertSame('Deploy machine', $this->deployClient->name);
    }

    public function test_only_the_team_owner_can_mint_a_client_registration_token(): void
    {
        $member = User::factory()->create();
        $this->team->users()->attach($member, ['role' => 'login']);

        $mint = fn (User $user, array $scopes) => $this->actingAs($user)->postJson('/oauth/machine-tokens/generate', [
            'client_id' => (string) $this->deployClient->id,
            'scopes' => $scopes,
        ]);

        foreach ([['client-registration'], ['openid', 'client-registration']] as $scopes) {
            $mint($member, $scopes)
                ->assertForbidden()
                ->assertJsonPath('error', 'access_denied')
                ->assertJsonPath('error_description', 'Only the team owner can mint a "client-registration" token.');
        }
        $this->assertSame(0, $this->deployClient->tokens()->count());

        $mint($member, ['openid'])->assertOk();
        $mint($this->owner, ['client-registration'])->assertOk();
    }

    /**
     * /oauth/token issues a dashboard client any scope it asks for, so the
     * registration endpoint also checks that the client itself was given
     * `client-registration`.
     */
    public function test_a_deploy_client_must_hold_the_registration_scope_itself(): void
    {
        foreach ([['openid'], [], null] as $scopes) {
            $client = $this->machineClient(['openid']);
            $client->forceFill(['scopes' => $scopes])->save();

            $token = $this->clientCredentialsToken($client, 'client-registration');

            $this->register($this->webApp(), $token)
                ->assertForbidden()
                ->assertJsonPath('error', 'insufficient_scope')
                ->assertJsonPath('error_description', 'The client holding this token was not given the "client-registration" scope.');
        }

        $this->assertSame(4, OAuthClient::count());
    }

    /**
     * The refresh grant reissues a refresh token's own scopes without checking
     * the client, so narrowing a client's scopes revokes the tokens it holds.
     */
    public function test_narrowing_a_clients_scopes_revokes_its_access_and_refresh_tokens(): void
    {
        $redirect = 'https://grafana.home.example/login/generic_oauth';
        $registered = $this->register($this->webApp(['scope' => 'openid profile email offline_access']))->assertCreated();
        $clientId = $registered->json('client_id');
        $secret = $registered->json('client_secret');

        $tokens = $this->signIn($clientId, $secret, $redirect, 'openid profile email')
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token']);

        $this->withToken($tokens->json('access_token'))->getJson(route('oidc.userinfo'))->assertOk();

        $this->withToken($registered->json('registration_access_token'))
            ->putJson($registered->json('registration_client_uri'), $this->webApp(['client_id' => $clientId, 'scope' => 'openid']))
            ->assertOk()
            ->assertJsonPath('scope', 'openid');

        $this->withToken($tokens->json('access_token'))->getJson(route('oidc.userinfo'))->assertUnauthorized();

        $this->withoutToken()->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $secret,
            'refresh_token' => $tokens->json('refresh_token'),
        ])->assertUnauthorized();
    }

    /**
     * /oauth/token issues a dashboard client any scope it asks for, so narrowing
     * its scopes in the dashboard leaves its tokens alone.
     */
    public function test_narrowing_a_dashboard_clients_scopes_keeps_its_tokens(): void
    {
        $client = $this->machineClient(['openid', 'forward-auth']);
        $token = $this->clientCredentialsToken($client, 'openid forward-auth');

        $this->actingAs($this->owner)->putJson('/oauth/clients/'.$client->id, [
            'team_id' => $this->team->id,
            'client_name' => 'Deploy machine',
            'grant_types' => ['client_credentials'],
            'scope' => 'openid',
            'token_endpoint_auth_method' => 'client_secret_basic',
        ])->assertOk()->assertJsonPath('scope', 'openid');

        $this->withToken($token)->getJson(route('oidc.machine_info'))->assertOk();
    }

    public function test_keeping_or_widening_a_clients_scopes_revokes_nothing(): void
    {
        $redirect = 'https://grafana.home.example/login/generic_oauth';
        $registered = $this->register($this->webApp(['scope' => 'openid profile email']))->assertCreated();
        $clientId = $registered->json('client_id');
        $secret = $registered->json('client_secret');

        $tokens = $this->signIn($clientId, $secret, $redirect, 'openid profile email')->assertOk();

        foreach (['openid profile email', 'openid profile email offline_access'] as $scope) {
            $this->withToken($registered->json('registration_access_token'))
                ->putJson($registered->json('registration_client_uri'), $this->webApp(['client_id' => $clientId, 'scope' => $scope]))
                ->assertOk();
        }

        $this->withToken($tokens->json('access_token'))->getJson(route('oidc.userinfo'))->assertOk();

        $this->withoutToken()->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $secret,
            'refresh_token' => $tokens->json('refresh_token'),
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    /**
     * The four registration routes share one limit of 30 requests a minute per
     * IP address, counted before the token is checked.
     */
    public function test_the_registration_endpoints_share_a_rate_limit_per_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson(route('oauth.register'), $this->webApp())->assertUnauthorized();
        }

        $this->postJson(route('oauth.register'), $this->webApp())->assertStatus(429);

        $uri = route('oauth.register.show', ['client_id' => $this->deployClient->id]);
        $this->getJson($uri)->assertStatus(429);
        $this->putJson($uri, $this->webApp())->assertStatus(429);
        $this->deleteJson($uri)->assertStatus(429);
    }

    public function test_an_update_must_name_the_client_and_may_not_send_server_issued_fields(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();
        $token = $registered->json('registration_access_token');
        $uri = $registered->json('registration_client_uri');
        $clientId = $registered->json('client_id');

        $this->withToken($token)->putJson($uri, $this->webApp())
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->withToken($token)->putJson($uri, $this->webApp(['client_id' => 'someone-else']))
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->withToken($token)->putJson($uri, $this->webApp(['client_id' => $clientId, 'registration_access_token' => $token]))
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->withToken($token)->putJson($uri, $this->webApp(['client_id' => $clientId, 'client_secret' => 'wrong']))
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->withToken($token)->putJson($uri, $this->webApp(['client_id' => $clientId, 'scope' => 'openid forward-auth']))
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->assertSame('Grafana', OAuthClient::find($clientId)->name);
    }

    public function test_an_update_that_drops_the_secret_makes_the_client_public_and_back(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();
        $token = $registered->json('registration_access_token');
        $uri = $registered->json('registration_client_uri');
        $clientId = $registered->json('client_id');

        $this->withToken($token)->putJson($uri, $this->webApp(['client_id' => $clientId, 'token_endpoint_auth_method' => 'none']))
            ->assertOk()
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonMissingPath('client_secret');
        $this->assertFalse(OAuthClient::find($clientId)->confidential());

        $confidential = $this->withToken($token)->putJson($uri, $this->webApp(['client_id' => $clientId]))
            ->assertOk()
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic');
        $this->assertNotEmpty($confidential->json('client_secret'), 'a newly issued secret is returned once');
        $this->assertSame($confidential->json('client_secret'), OAuthClient::find($clientId)->secret);
    }

    public function test_an_update_that_moves_a_trusted_client_drops_the_trust(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();
        $client = OAuthClient::find($registered->json('client_id'));
        $client->forceFill(['first_party' => true])->save();

        $this->withToken($registered->json('registration_access_token'))
            ->putJson($registered->json('registration_client_uri'), $this->webApp([
                'client_id' => $registered->json('client_id'),
                'redirect_uris' => ['https://elsewhere.example/cb'],
            ]))
            ->assertOk();

        $this->assertFalse($client->refresh()->first_party);
    }

    public function test_the_registration_access_token_is_never_exposed_by_the_dashboard(): void
    {
        $this->register($this->webApp())->assertCreated();

        $listed = $this->actingAs($this->owner)->getJson('/oauth/clients')->assertOk()->json();

        $this->assertNotEmpty($listed);
        foreach ($listed as $client) {
            $this->assertArrayNotHasKey('registration_access_token', $client);
            $this->assertArrayNotHasKey('secret', $client);
            $this->assertArrayNotHasKey('client_secret', $client);
        }
    }

    /**
     * Revoking tokens on narrowing is a bulk update, so it must stay limited to
     * the client that was narrowed.
     */
    public function test_narrowing_one_clients_scopes_leaves_other_clients_tokens_alone(): void
    {
        $redirect = 'https://grafana.home.example/login/generic_oauth';
        $narrowed = $this->register($this->webApp())->assertCreated();
        $other = $this->register($this->webApp(['client_name' => 'Other']))->assertCreated();

        $this->signIn($narrowed->json('client_id'), $narrowed->json('client_secret'), $redirect, 'openid email')->assertOk();
        $tokens = $this->signIn($other->json('client_id'), $other->json('client_secret'), $redirect, 'openid email')->assertOk();

        $this->withToken($narrowed->json('registration_access_token'))
            ->putJson($narrowed->json('registration_client_uri'), $this->webApp(['client_id' => $narrowed->json('client_id'), 'scope' => 'openid']))
            ->assertOk();

        $this->assertSame(0, OAuthClient::find($narrowed->json('client_id'))->tokens()->where('revoked', false)->count());

        $this->withToken($tokens->json('access_token'))->getJson(route('oidc.userinfo'))->assertOk();
        $this->withoutToken()->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $other->json('client_id'),
            'client_secret' => $other->json('client_secret'),
            'refresh_token' => $tokens->json('refresh_token'),
        ])->assertOk();
    }

    /**
     * Passport reads a null scopes column as every scope, so any list narrows it.
     */
    public function test_giving_scopes_to_an_unlimited_client_revokes_its_tokens(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();
        $client = OAuthClient::find($registered->json('client_id'));
        $client->forceFill(['scopes' => null])->save();
        $this->signIn($registered->json('client_id'), $registered->json('client_secret'), $client->redirect, 'openid')->assertOk();

        $this->withToken($registered->json('registration_access_token'))
            ->putJson($registered->json('registration_client_uri'), $this->webApp(['client_id' => $registered->json('client_id')]))
            ->assertOk();

        $this->assertSame([true], $client->tokens()->toBase()->pluck('revoked')->map(fn ($revoked) => (bool) $revoked)->all());
    }

    #[DataProvider('serverIssuedFields')]
    public function test_an_update_may_not_send_a_server_issued_field(string $field, mixed $value): void
    {
        $registered = $this->register($this->webApp())->assertCreated();

        $this->withToken($registered->json('registration_access_token'))
            ->putJson($registered->json('registration_client_uri'), $this->webApp([
                'client_id' => $registered->json('client_id'),
                'client_name' => 'Renamed',
                $field => $value,
            ]))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_client_metadata')
            ->assertJsonPath('error_description', "{$field} is issued by the server and may not be sent in an update.");

        $this->assertSame('Grafana', OAuthClient::find($registered->json('client_id'))->name);
    }

    public static function serverIssuedFields(): array
    {
        return [
            'registration_access_token' => ['registration_access_token', 'anything'],
            'registration_client_uri' => ['registration_client_uri', 'https://elsewhere.example/'],
            'client_secret_expires_at' => ['client_secret_expires_at', 0],
            'client_id_issued_at' => ['client_id_issued_at', 1],
        ];
    }

    public function test_a_public_client_may_not_send_a_secret_in_an_update(): void
    {
        $registered = $this->register($this->webApp(['token_endpoint_auth_method' => 'none']))->assertCreated();

        foreach (['', 'guess'] as $secret) {
            $this->withToken($registered->json('registration_access_token'))
                ->putJson($registered->json('registration_client_uri'), $this->webApp([
                    'client_id' => $registered->json('client_id'),
                    'token_endpoint_auth_method' => 'none',
                    'client_secret' => $secret,
                ]))
                ->assertStatus(400)
                ->assertJsonPath('error_description', 'client_secret does not match the secret issued to this client.');
        }
    }

    public function test_deleting_a_registered_client_in_the_dashboard_ends_its_registration_access_token(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();

        $this->actingAs($this->owner)->deleteJson('/oauth/clients/'.$registered->json('client_id'))->assertNoContent();

        $this->withToken($registered->json('registration_access_token'))
            ->getJson($registered->json('registration_client_uri'))
            ->assertUnauthorized();
        $this->assertNull(OAuthClient::find($registered->json('client_id'))->registration_access_token);
    }

    public function test_a_client_revoked_by_other_means_cannot_be_managed(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();
        OAuthClient::whereKey($registered->json('client_id'))->update(['revoked' => true]);

        $this->withToken($registered->json('registration_access_token'))
            ->getJson($registered->json('registration_client_uri'))
            ->assertUnauthorized();
    }

    /**
     * Client ids are bigints: PostgreSQL raises an error when one is compared
     * with text, so anything else must be refused before the query.
     */
    public function test_a_client_id_that_is_not_a_number_is_refused_without_a_query(): void
    {
        DB::enableQueryLog();

        $this->withToken(Str::random(64))->getJson('/api/oauth/register/not-a-number')
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token');

        $this->assertSame([], array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'oauth_clients')));
    }

    public function test_one_address_using_up_the_rate_limit_does_not_block_another(): void
    {
        $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson(route('oauth.register'), $this->webApp());

        for ($i = 0; $i < 30; $i++) {
            $from('192.0.2.1')->assertUnauthorized();
        }

        $from('192.0.2.1')->assertStatus(429);
        $from('192.0.2.2')->assertUnauthorized();
    }

    public function test_a_serialized_client_hides_its_registration_access_token_hash(): void
    {
        $registered = $this->register($this->webApp())->assertCreated();

        $client = OAuthClient::find($registered->json('client_id'))->toArray();

        $this->assertArrayNotHasKey('registration_access_token', $client);
        $this->assertArrayNotHasKey('secret', $client);
    }
}
