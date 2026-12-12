<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Passkey;
use Tests\Support\SoftwareSecurityKey;
use Tests\TestCase;

class SecurityKeyTest extends TestCase
{
    use RefreshDatabase;

    private function key(?string $origin = null): SoftwareSecurityKey
    {
        return new SoftwareSecurityKey($origin ?? config('app.url'));
    }

    private function register(User $user, SoftwareSecurityKey $key): TestResponse
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $options = $this->getJson('/user/passkeys/options')->assertOk()->json('options');

        return $this->postJson('/user/passkeys', ['name' => 'Blue key', 'credential' => $key->register($options)]);
    }

    private function userWith(SoftwareSecurityKey $key, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->register($user, $key)->assertOk();
        auth()->guard('web')->logout();
        $this->flushSession();

        return $user;
    }

    private function signInOptions(string $email): array
    {
        return $this->getJson('/passkeys/login/options?email='.urlencode($email))->assertOk()->json('options');
    }

    public function test_a_new_key_only_needs_a_touch(): void
    {
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);

        $this->getJson('/user/passkeys/options')
            ->assertOk()
            ->assertJsonPath('options.authenticatorSelection.authenticatorAttachment', 'cross-platform')
            ->assertJsonPath('options.authenticatorSelection.userVerification', 'discouraged')
            ->assertJsonPath('options.authenticatorSelection.residentKey', 'discouraged')
            ->assertJsonMissingPath('options.authenticatorSelection.requireResidentKey');
    }

    public function test_changing_keys_needs_a_confirmed_password(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $this->actingAs($user);

        $this->getJson('/user/passkeys/options')->assertStatus(423);
        $this->postJson('/user/passkeys')->assertStatus(423);
        $this->deleteJson('/user/passkeys/'.$user->passkeys()->sole()->id)->assertStatus(423);
    }

    public function test_the_profile_page_lists_keys_without_their_key_material(): void
    {
        $user = $this->userWith($this->key());

        $keys = $this->actingAs($user)->get('/user/profile')->assertOk()->inertiaProps('securityKeys');

        $this->assertCount(1, $keys);
        $this->assertSame('Blue key', $keys[0]['name']);
        $this->assertEqualsCanonicalizing(['id', 'name', 'last_used_at', 'created_at'], array_keys($keys[0]));
    }

    public function test_a_key_can_be_removed_by_its_owner_only(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $passkey = $user->passkeys()->sole();

        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson("/user/passkeys/{$passkey->id}")->assertForbidden();
        $this->actingAs($user)->deleteJson("/user/passkeys/{$passkey->id}")->assertOk();

        $this->assertModelMissing($passkey);
    }

    public function test_the_same_key_cannot_be_registered_twice(): void
    {
        $key = $this->key();
        $this->userWith($key);

        $this->register(User::factory()->create(), $key)->assertJsonValidationErrors('credential');
        $this->assertSame(1, Passkey::count());
    }

    public function test_a_touch_signs_in_and_returns_where_to_go_next(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $this->withSession(['url.intended' => 'https://app.example.com/start']);

        $options = $this->signInOptions($user->email);
        $this->assertSame('discouraged', $options['userVerification']);
        $this->assertSame([$key->id()], array_column($options['allowCredentials'], 'id'));

        $this->postJson('/passkeys/login', ['credential' => $key->signIn($options)])
            ->assertOk()
            ->assertExactJson(['redirect' => 'https://app.example.com/start']);

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->passkeys()->sole()->last_used_at);
    }

    public function test_a_key_is_enough_for_an_account_with_two_factor_codes(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();

        $this->postJson('/passkeys/login', ['credential' => $key->signIn($this->signInOptions($user->email))])->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_key_does_not_open_another_account(): void
    {
        $mine = $this->key();
        $this->userWith($mine);
        $other = $this->userWith($this->key());

        $this->postJson('/passkeys/login', ['credential' => $mine->signIn($this->signInOptions($other->email))])
            ->assertJsonValidationErrors('credential');
        $this->assertGuest();

        $this->postJson('/passkeys/login', ['credential' => $mine->signIn($this->signInOptions('nobody@example.com'))])
            ->assertJsonValidationErrors('credential');
        $this->assertGuest();
    }

    public function test_an_answer_works_once(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $answer = $key->signIn($this->signInOptions($user->email));

        $this->postJson('/passkeys/login', ['credential' => $answer])->assertOk();
        auth()->guard('web')->logout();

        $this->postJson('/passkeys/login', ['credential' => $answer])->assertJsonValidationErrors('credential');
        $this->assertGuest();
    }

    public function test_a_copied_key_is_refused(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $key->counter = 0;

        $this->postJson('/passkeys/login', ['credential' => $key->signIn($this->signInOptions($user->email))])
            ->assertJsonValidationErrors('credential');
        $this->assertGuest();
    }

    public function test_an_answer_for_another_site_is_refused(): void
    {
        $key = $this->key();
        $user = $this->userWith($key);
        $key->origin = 'https://not-authair.example';

        $this->postJson('/passkeys/login', ['credential' => $key->signIn($this->signInOptions($user->email))])
            ->assertJsonValidationErrors('credential');
        $this->assertGuest();
    }

    public function test_an_email_without_keys_gets_a_steady_decoy(): void
    {
        $withoutKey = User::factory()->create();

        foreach ([$withoutKey->email, 'nobody@example.com'] as $email) {
            $first = $this->signInOptions($email)['allowCredentials'];

            $this->assertNotEmpty($first);
            $this->assertSame($first, $this->signInOptions($email)['allowCredentials']);
            $this->assertSame(strlen($this->key()->id()), strlen($first[0]['id']));
            $this->assertSame(['type', 'id'], array_keys($first[0]));
        }
    }

    public function test_signing_in_needs_an_email(): void
    {
        $this->getJson('/passkeys/login/options')->assertJsonValidationErrors('email');
    }

    public function test_a_touch_does_not_stand_in_for_the_password(): void
    {
        $key = $this->key();
        $this->actingAs($this->userWith($key));

        $options = $this->getJson('/passkeys/confirm/options')->assertOk()->json('options');
        $this->assertSame('required', $options['userVerification']);

        $this->postJson('/passkeys/confirm', ['credential' => $key->signIn($options)])->assertJsonValidationErrors('credential');
        $this->getJson('/user/passkeys/options')->assertStatus(423);
    }
}
