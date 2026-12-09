<?php

namespace Tests\Feature;

use App\Models\Social;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/**
 * A social login records when the provider's token expires. Providers that issue
 * tokens without an expiry send no expires_in, and then nothing is recorded.
 */
class SocialLoginExpiryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_provider_expiry_is_recorded_when_linking(): void
    {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $user = User::factory()->create();
        $this->fakeProvider(3600);

        $this->actingAs($user)->get('/callback/fake-hub')->assertRedirect('/dashboard');

        $this->assertSame(
            Carbon::parse('2026-01-01 01:00:00')->toDateTimeString(),
            Carbon::parse(Social::sole()->expires_at)->toDateTimeString(),
        );
    }

    public function test_no_expiry_is_recorded_when_the_provider_sends_none(): void
    {
        $user = User::factory()->create();
        $this->fakeProvider(null);

        $this->actingAs($user)->get('/callback/fake-hub')->assertRedirect('/dashboard');

        $this->assertNull(Social::sole()->expires_at);
    }

    public function test_no_expiry_is_recorded_on_a_repeat_login_when_the_provider_sends_none(): void
    {
        $user = User::factory()->create();
        $user->socials()->create([
            'provider' => 'fake-hub',
            'provider_id' => 31038482,
            'email' => 'fake@example.com',
            'expires_at' => now()->addHour(),
        ]);
        $this->fakeProvider(null);

        $this->get('/callback/fake-hub')->assertRedirect('/dashboard');

        $this->assertNull(Social::sole()->expires_at);
    }

    public function test_no_expiry_is_recorded_on_the_team_callback_when_the_provider_sends_none(): void
    {
        $user = User::factory()->create();
        $this->fakeProvider(null, stateless: false);

        $this->actingAs($user)->get('/callback/fake-hub/team')->assertRedirect('/dashboard');

        $this->assertNull(Social::sole()->expires_at);
    }

    public function test_a_provider_expiry_is_recorded_on_the_team_callback(): void
    {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $user = User::factory()->create();
        $this->fakeProvider(3600, stateless: false);

        $this->actingAs($user)->get('/callback/fake-hub/team')->assertRedirect('/dashboard');

        $this->assertSame(
            Carbon::parse('2026-01-01 01:00:00')->toDateTimeString(),
            Carbon::parse(Social::sole()->expires_at)->toDateTimeString(),
        );
    }

    private function fakeProvider(?int $expiresIn, bool $stateless = true): void
    {
        $socialUser = (new SocialiteUser)->map(['id' => 31038482, 'email' => 'fake@example.com']);
        $socialUser->setExpiresIn($expiresIn);

        $this->app->make(SocialiteFactory::class)->extend('fake-hub', function () use ($socialUser, $stateless) {
            $provider = \Mockery::mock(AbstractProvider::class);
            if ($stateless) {
                $provider->shouldReceive('stateless')->once()->andReturnSelf();
            }
            $provider->shouldReceive('user')->once()->andReturn($socialUser);

            return $provider;
        });
    }
}
