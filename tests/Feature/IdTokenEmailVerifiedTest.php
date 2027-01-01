<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Tests\TestCase;

/**
 * An app may match accounts on the id_token's email, so the id_token has to say
 * whether the user has proved that address is theirs.
 */
class IdTokenEmailVerifiedTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'passport.public_key' => base_path('tests/Feature/test-public.key'),
            'passport.private_key' => base_path('tests/Feature/test-private.key'),
        ]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Notification::fake();

        $this->user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $this->user->id, 'personal_team' => false]);
        $this->client = app(ClientRepository::class)->create($this->user->id, 'App', 'http://localhost/callback');
        $this->client->team_id = $team->id;
        $this->client->save();
    }

    public function test_a_verified_email_is_marked_verified(): void
    {
        $claims = $this->idTokenClaims($this->signIn());

        $this->assertSame($this->user->email, $claims['email']);
        $this->assertTrue($claims['email_verified']);
    }

    public function test_a_changed_email_is_marked_unverified(): void
    {
        $this->changeEmail('someone-else@example.com');

        $claims = $this->idTokenClaims($this->signIn());

        $this->assertSame('someone-else@example.com', $claims['email']);
        $this->assertFalse($claims['email_verified']);
    }

    public function test_refreshing_after_a_change_marks_the_email_unverified(): void
    {
        $tokens = $this->signIn();
        $this->changeEmail('someone-else@example.com');

        $claims = $this->idTokenClaims($this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $this->client->id,
            'client_secret' => $this->client->secret,
            'refresh_token' => $tokens->json('refresh_token'),
        ]));

        $this->assertSame('someone-else@example.com', $claims['email']);
        $this->assertFalse($claims['email_verified']);
    }

    public function test_the_claim_needs_the_email_scope(): void
    {
        $claims = $this->idTokenClaims($this->signIn('openid profile'));

        $this->assertArrayNotHasKey('email', $claims);
        $this->assertArrayNotHasKey('email_verified', $claims);
    }

    private function changeEmail(string $email): void
    {
        $this->actingAs($this->user)
            ->put('/user/profile-information', ['name' => $this->user->name, 'email' => $email])
            ->assertSessionHasNoErrors();

        $this->user->refresh();
    }

    private function signIn(string $scope = 'openid profile email'): TestResponse
    {
        $verifier = str_repeat('a', 64);
        $request = [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect,
            'scope' => $scope,
            'state' => 'state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'team_id' => $this->client->team_id,
        ];

        $this->actingAs($this->user)->get('/oauth/authorize?'.http_build_query($request))->assertOk();
        $approval = $this->post('/oauth/authorize', $request)->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $callback);

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $this->client->id,
            'client_secret' => $this->client->secret,
            'redirect_uri' => $this->client->redirect,
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ]);
    }

    private function idTokenClaims(TestResponse $response): array
    {
        $response->assertOk();

        return (new Parser(new JoseEncoder))->parse($response->json('id_token'))->claims()->all();
    }
}
