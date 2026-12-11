<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
use Tests\TestCase;

/**
 * The sign-in forms post through Inertia, whose background request cannot follow a
 * redirect to another domain or to a page that is not an Inertia page. When sign-in
 * was started by such a page, the response has to make the browser leave for it.
 */
class SignInIntendedUrlTest extends TestCase
{
    use RefreshDatabase;

    private const INTENDED = 'https://app.example.com/dashboard?x=1';

    private function postAsInertia(string $uri, array $data): TestResponse
    {
        return $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])->post($uri, $data);
    }

    private function assertLeavesForIntendedUrl(TestResponse $response): void
    {
        $this->assertAuthenticated();
        $response->assertStatus(409)
            ->assertHeader('X-Inertia-Location', self::INTENDED)
            ->assertSessionMissing('url.intended');
    }

    public function test_password_sign_in_leaves_for_the_intended_url(): void
    {
        $user = User::factory()->create();

        $this->withSession(['url.intended' => self::INTENDED]);

        $this->assertLeavesForIntendedUrl($this->postAsInertia('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]));
    }

    public function test_two_factor_sign_in_leaves_for_the_intended_url(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->withSession(['url.intended' => self::INTENDED]);

        $this->postAsInertia('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHas('url.intended', self::INTENDED);
        $this->assertGuest();

        $this->assertLeavesForIntendedUrl(
            $this->postAsInertia('/two-factor-challenge', ['recovery_code' => 'recovery-code'])
        );
    }

    public function test_registration_leaves_for_the_intended_url(): void
    {
        $this->withSession(['url.intended' => self::INTENDED]);

        $this->assertLeavesForIntendedUrl($this->postAsInertia('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => Jetstream::hasTermsAndPrivacyPolicyFeature(),
        ]));
    }

    public function test_sign_in_without_an_intended_url_goes_to_the_dashboard(): void
    {
        $user = User::factory()->create();

        $this->postAsInertia('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(RouteServiceProvider::HOME);
    }

    public function test_sign_in_outside_inertia_is_redirected_to_the_intended_url(): void
    {
        $user = User::factory()->create();

        $this->withSession(['url.intended' => self::INTENDED])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(self::INTENDED);
    }
}
