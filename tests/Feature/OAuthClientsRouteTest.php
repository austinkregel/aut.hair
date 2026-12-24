<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Client;
use Tests\TestCase;

class OAuthClientsRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_oauth_clients_index_requires_authentication(): void
    {
        $response = $this->get('/oauth/clients');

        $response->assertRedirect(route('login'));
    }

    public function test_user_can_list_clients_for_current_team_and_switch_by_team_id(): void
    {
        $owner = User::factory()->create();
        $teamA = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $teamB = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);

        $owner->teams()->attach($teamA, ['role' => 'admin']);
        $owner->teams()->attach($teamB, ['role' => 'admin']);
        $owner->switchTeam($teamA);

        $clientA = Client::create([
            'user_id' => null,
            'team_id' => $teamA->id,
            'name' => 'Team A Client',
            'secret' => 'secret',
            'redirect' => 'http://localhost/a/callback',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
        ]);

        $clientB = Client::create([
            'user_id' => null,
            'team_id' => $teamB->id,
            'name' => 'Team B Client',
            'secret' => 'secret',
            'redirect' => 'http://localhost/b/callback',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
        ]);

        $this->actingAs($owner);

        $resp = $this->getJson('/oauth/clients');
        $resp->assertOk();
        $resp->assertJsonFragment(['client_id' => (string) $clientA->id, 'client_name' => $clientA->name]);
        $resp->assertJsonMissing(['client_id' => (string) $clientB->id, 'client_name' => $clientB->name]);

        $resp = $this->getJson('/oauth/clients?team_id='.$teamB->id);
        $resp->assertOk();
        $resp->assertJsonFragment(['client_id' => (string) $clientB->id, 'client_name' => $clientB->name]);
        $resp->assertJsonMissing(['client_id' => (string) $clientA->id, 'client_name' => $clientA->name]);
    }

    public function test_owner_can_create_update_and_delete_client_for_selected_team(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $owner->teams()->attach($team, ['role' => 'admin']);
        $owner->switchTeam($team);

        $this->actingAs($owner);

        $create = $this->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Created Client',
            'redirect_uris' => ['http://localhost/callback'],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scope' => 'openid profile',
        ]);

        $create->assertCreated()
            ->assertJsonPath('client_name', 'Created Client')
            ->assertJsonPath('redirect_uris', ['http://localhost/callback'])
            ->assertJsonPath('scope', 'openid profile')
            ->assertJsonPath('token_endpoint_auth_method', 'none');
        $createdId = $create->json('client_id');
        $this->assertNotNull($createdId);

        $this->assertDatabaseHas('oauth_clients', [
            'id' => $createdId,
            'team_id' => $team->id,
            'revoked' => 0,
            'name' => 'Created Client',
        ]);

        $update = $this->putJson('/oauth/clients/'.$createdId, [
            'team_id' => $team->id,
            'client_name' => 'Updated Client',
            'redirect_uris' => ['http://localhost/updated'],
            'token_endpoint_auth_method' => 'client_secret_basic',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scope' => 'openid',
        ]);

        // Switching to confidential issues a secret, returned only in this response.
        $update->assertOk()->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic');
        $this->assertNotEmpty($update->json('client_secret'));
        $this->assertDatabaseHas('oauth_clients', [
            'id' => $createdId,
            'team_id' => $team->id,
            'name' => 'Updated Client',
            'redirect' => 'http://localhost/updated',
            'revoked' => 0,
        ]);

        $delete = $this->delete('/oauth/clients/'.$createdId);
        $delete->assertNoContent();

        $this->assertDatabaseHas('oauth_clients', [
            'id' => $createdId,
            'revoked' => 1,
        ]);
    }

    public function test_confidential_client_creation_returns_the_secret_and_public_does_not(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $owner->teams()->attach($team, ['role' => 'admin']);
        $owner->switchTeam($team);

        $this->actingAs($owner);

        // A confidential client must surface its secret once on creation.
        $confidential = $this->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Confidential Client',
            'redirect_uris' => ['http://localhost/callback'],
            'token_endpoint_auth_method' => 'client_secret_basic',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scope' => 'openid',
        ]);

        $confidential->assertCreated();
        $this->assertNotEmpty($confidential->json('client_secret'));
        $this->assertSame(0, $confidential->json('client_secret_expires_at'));

        // The secret is shown only once: listing never includes it.
        $listed = collect($this->getJson('/oauth/clients')->json())->firstWhere('client_id', $confidential->json('client_id'));
        $this->assertArrayNotHasKey('client_secret', $listed);
        $this->assertArrayNotHasKey('secret', $listed);

        // A public (PKCE) client has no secret.
        $public = $this->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Public Client',
            'redirect_uris' => ['http://localhost/callback'],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scope' => 'openid',
        ]);

        $public->assertCreated();
        $this->assertArrayNotHasKey('client_secret', $public->json());
    }

    public function test_non_owner_cannot_create_update_or_delete_clients(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);

        $owner->teams()->attach($team, ['role' => 'admin']);
        $member->teams()->attach($team, ['role' => 'admin']);
        $member->switchTeam($team);

        $client = Client::create([
            'user_id' => null,
            'team_id' => $team->id,
            'name' => 'Team Client',
            'secret' => 'secret',
            'redirect' => 'http://localhost/callback',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
        ]);

        $this->actingAs($member);

        $this->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Nope',
            'redirect_uris' => ['http://localhost/callback'],
        ])->assertForbidden();

        $this->putJson('/oauth/clients/'.$client->id, [
            'team_id' => $team->id,
            'client_name' => 'Nope',
            'redirect_uris' => ['http://localhost/updated'],
        ])->assertForbidden();

        $this->delete('/oauth/clients/'.$client->id)->assertForbidden();
    }

    public function test_user_cannot_update_or_delete_a_client_from_another_team_by_passing_a_team_they_own(): void
    {
        $teamAOwner = User::factory()->create();
        $teamA = Team::factory()->create(['user_id' => $teamAOwner->id, 'personal_team' => false]);
        $teamAOwner->teams()->attach($teamA, ['role' => 'admin']);

        $attacker = User::factory()->create();
        $teamB = Team::factory()->create(['user_id' => $attacker->id, 'personal_team' => false]);
        $attacker->teams()->attach($teamB, ['role' => 'admin']);
        $attacker->switchTeam($teamB);

        $victimClient = Client::create([
            'user_id' => null,
            'team_id' => $teamA->id,
            'name' => 'Victim Client',
            'secret' => 'secret',
            'redirect' => 'http://localhost/victim',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
        ]);

        $this->actingAs($attacker);

        $this->putJson('/oauth/clients/'.$victimClient->id, [
            'team_id' => $teamB->id,
            'client_name' => 'Stolen',
            'redirect_uris' => ['http://localhost/stolen'],
        ])->assertForbidden();

        $this->delete('/oauth/clients/'.$victimClient->id)->assertForbidden();
    }

    public function test_multiple_redirect_uris_are_stored_the_way_passport_reads_them(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $owner->teams()->attach($team, ['role' => 'admin']);
        $owner->switchTeam($team);

        $create = $this->actingAs($owner)->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Two Redirects',
            'redirect_uris' => ['https://a.example.com/cb', 'https://b.example.com/cb'],
            'grant_types' => ['authorization_code'],
            'scope' => 'openid',
        ])->assertCreated();

        // Passport splits the redirect column on commas (Bridge\Client).
        $this->assertDatabaseHas('oauth_clients', [
            'id' => $create->json('client_id'),
            'redirect' => 'https://a.example.com/cb,https://b.example.com/cb',
        ]);
    }

    public function test_a_newline_separated_redirect_column_is_listed_as_separate_uris_and_saved_comma_separated(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $owner->teams()->attach($team, ['role' => 'admin']);
        $owner->switchTeam($team);

        $client = Client::create([
            'user_id' => null,
            'team_id' => $team->id,
            'name' => 'Newline Client',
            'secret' => 'secret',
            'redirect' => "https://a.example/cb\nhttps://b.example/cb",
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'scopes' => ['openid'],
        ]);
        $client->forceFill(['first_party' => true])->save();

        $this->actingAs($owner);

        $listed = collect($this->getJson('/oauth/clients')->assertOk()->json())
            ->firstWhere('client_id', (string) $client->id);
        $this->assertSame(['https://a.example/cb', 'https://b.example/cb'], $listed['redirect_uris']);

        $this->putJson('/oauth/clients/'.$client->id, [
            'team_id' => $team->id,
            'client_name' => $listed['client_name'],
            'redirect_uris' => $listed['redirect_uris'],
            'grant_types' => $listed['grant_types'],
            'scope' => $listed['scope'],
            'token_endpoint_auth_method' => $listed['token_endpoint_auth_method'],
        ])->assertOk();

        $this->assertDatabaseHas('oauth_clients', [
            'id' => $client->id,
            'redirect' => 'https://a.example/cb,https://b.example/cb',
            'first_party' => true,
        ]);
    }

    /**
     * The dashboard saves a client by sending back what it listed. Grant types
     * outside its presets and client_secret_post are kept as they are.
     */
    public function test_a_listed_client_saved_back_unchanged_keeps_its_grants_and_auth_method(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $owner->teams()->attach($team, ['role' => 'admin']);
        $owner->switchTeam($team);

        $this->actingAs($owner);

        $created = $this->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Mixed Grants',
            'redirect_uris' => ['https://app.example.com/cb'],
            'grant_types' => ['authorization_code', 'client_credentials'],
            'scope' => 'openid',
            'token_endpoint_auth_method' => 'client_secret_post',
        ])->assertCreated();

        $listed = collect($this->getJson('/oauth/clients')->assertOk()->json())
            ->firstWhere('client_id', $created->json('client_id'));
        $this->assertSame(['authorization_code', 'client_credentials'], $listed['grant_types']);
        $this->assertSame('client_secret_post', $listed['token_endpoint_auth_method']);

        $this->putJson('/oauth/clients/'.$listed['client_id'], [
            'team_id' => $team->id,
            'client_name' => $listed['client_name'],
            'redirect_uris' => $listed['redirect_uris'],
            'grant_types' => $listed['grant_types'],
            'scope' => $listed['scope'],
            'token_endpoint_auth_method' => $listed['token_endpoint_auth_method'],
        ])
            ->assertOk()
            ->assertJsonPath('grant_types', ['authorization_code', 'client_credentials'])
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_post')
            ->assertJsonMissingPath('client_secret');
    }

    public function test_invalid_metadata_is_a_validation_error_on_the_field(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $owner->teams()->attach($team, ['role' => 'admin']);
        $owner->switchTeam($team);

        $this->actingAs($owner)->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Fragment',
            'redirect_uris' => ['https://app.example.com/cb#frag'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['redirect_uris']);

        $this->actingAs($owner)->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'client_name' => 'Bad scope',
            'redirect_uris' => ['https://app.example.com/cb'],
            'scope' => 'openid not-a-scope',
        ])->assertUnprocessable()->assertJsonValidationErrors(['scope']);

        // A native app's custom-scheme redirect has no host to name the client after.
        $this->actingAs($owner)->postJson('/oauth/clients', [
            'team_id' => $team->id,
            'redirect_uris' => ['com.example.app:/oauth/callback'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['client_name']);
    }

    /**
     * Holding a registration access token is what marks a client as registered
     * through RFC 7591, which limits it to its scopes at /oauth/token.
     */
    public function test_a_client_created_in_the_dashboard_has_no_registration_access_token(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();

        $created = $this->actingAs($owner)->postJson('/oauth/clients', [
            'client_name' => 'Dashboard',
            'redirect_uris' => ['https://app.example.com/cb'],
        ])->assertCreated()->assertJsonMissingPath('registration_access_token');

        $this->assertDatabaseHas('oauth_clients', [
            'id' => $created->json('client_id'),
            'registration_access_token' => null,
        ]);
    }

    public function test_a_user_without_a_team_cannot_create_a_client(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/oauth/clients', [
            'client_name' => 'Orphan',
            'redirect_uris' => ['https://app.example.com/cb'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['team_id']);

        $this->assertDatabaseCount('oauth_clients', 0);
    }
}
