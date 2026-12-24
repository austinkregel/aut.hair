<?php

namespace Tests\Feature;

use App\Models\OAuthClient;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\ClientRepository;
use Tests\Support\SoftwareSecurityKey;
use Tests\TestCase;

class TrustedAppsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['user_id' => $this->user->id]);
        config(['auth.admin_emails' => ['admin@example.com']]);
    }

    private function client(bool $trusted): OAuthClient
    {
        $client = app(ClientRepository::class)->create(null, 'Machines', 'https://machines.example.com/auth/callback');
        $client->forceFill(['team_id' => $this->team->id, 'first_party' => $trusted])->save();

        return $client;
    }

    private function authorizeUrl(OAuthClient $client): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect,
            'scope' => 'openid profile email',
            'state' => 'abc',
            'nonce' => 'n1',
        ]);
    }

    public function test_only_an_administrator_can_trust_an_app(): void
    {
        $client = $this->client(trusted: false);

        $this->actingAs($this->user)->get('/user/admin/trusted-apps')->assertNotFound();
        $this->actingAs($this->user)->put("/user/admin/trusted-apps/{$client->id}", ['first_party' => true])->assertNotFound();
        $this->assertFalse($client->refresh()->first_party);

        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->actingAs($admin)->put("/user/admin/trusted-apps/{$client->id}", ['first_party' => true])->assertRedirect();
        $this->assertTrue($client->refresh()->first_party);

        $apps = $this->actingAs($admin)->get('/user/admin/trusted-apps')->assertOk()->inertiaProps('apps');
        $this->assertSame([[
            'id' => $client->id,
            'name' => 'Machines',
            'redirect' => 'https://machines.example.com/auth/callback',
            'team' => $this->team->name,
            'first_party' => true,
        ]], $apps);
    }

    public function test_a_team_owner_cannot_trust_their_own_app(): void
    {
        $client = $this->client(trusted: false);

        $this->actingAs($this->user)->putJson("/oauth/clients/{$client->id}", [
            'team_id' => $this->team->id,
            'client_name' => 'Machines',
            'redirect_uris' => [$client->redirect],
            'first_party' => true,
        ])->assertOk();

        $this->assertFalse($client->refresh()->first_party);
    }

    public function test_a_new_redirect_address_removes_the_trust(): void
    {
        $client = $this->client(trusted: true);
        $update = ['team_id' => $this->team->id, 'client_name' => 'Renamed', 'redirect_uris' => [$client->redirect]];

        $this->actingAs($this->user)->putJson("/oauth/clients/{$client->id}", $update)->assertOk();
        $this->assertTrue($client->refresh()->first_party);

        $this->putJson("/oauth/clients/{$client->id}", ['redirect_uris' => ['https://elsewhere.example.com/']] + $update)->assertOk();
        $this->assertFalse($client->refresh()->first_party);
    }

    public function test_an_app_that_is_not_trusted_asks_for_consent(): void
    {
        $this->actingAs($this->user)
            ->get($this->authorizeUrl($this->client(trusted: false)))
            ->assertOk()
            ->assertSee('Authorize your account');
    }

    public function test_a_trusted_app_still_needs_a_team_with_access(): void
    {
        $this->actingAs(User::factory()->create())
            ->get($this->authorizeUrl($this->client(trusted: true)))
            ->assertForbidden();
    }

    /**
     * What a device without a browser does: open the app, touch the key, follow the redirects.
     */
    public function test_a_touch_on_the_key_signs_in_to_a_trusted_app(): void
    {
        $key = new SoftwareSecurityKey(config('app.url'));
        $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson('/user/passkeys', [
            'name' => 'Blue key',
            'credential' => $key->register($this->getJson('/user/passkeys/options')->json('options')),
        ])->assertOk();
        auth()->guard('web')->logout();
        $this->flushSession();

        $client = $this->client(trusted: true);
        $this->get($this->authorizeUrl($client))->assertRedirect(route('login'));

        $options = $this->getJson('/passkeys/login/options?email='.urlencode($this->user->email))->json('options');
        $next = $this->postJson('/passkeys/login', ['credential' => $key->signIn($options)])->assertOk()->json('redirect');
        $this->assertStringContainsString('/oauth/authorize?', $next);

        $callback = $this->get($next)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://machines.example.com/auth/callback?code=', $callback);
        parse_str(parse_url($callback, PHP_URL_QUERY), $query);
        $this->assertSame('abc', $query['state']);

        $token = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->id,
            'client_secret' => $client->secret,
            'redirect_uri' => $client->redirect,
            'code' => $query['code'],
        ])->assertOk();
        $claims = json_decode(base64_decode(strtr(explode('.', $token->json('id_token'))[1], '-_', '+/')), true);
        $this->assertSame((string) $this->user->id, $claims['sub']);
        $this->assertSame('n1', $claims['nonce']);
        $this->assertDatabaseHas('oauth_access_tokens', ['client_id' => $client->id, 'team_id' => $this->team->id]);
    }
}
