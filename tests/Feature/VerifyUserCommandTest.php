<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerifyUserCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_verifies_only_the_named_user(): void
    {
        $user = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();

        $this->artisan('user:verify', ['email' => $user->email])
            ->expectsOutput("Verified {$user->email} ({$user->name}).")
            ->assertSuccessful();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    public function test_an_unknown_address_fails(): void
    {
        $this->artisan('user:verify', ['email' => 'nobody@example.com'])
            ->expectsOutput('No user has the email address nobody@example.com.')
            ->assertFailed();
    }

    public function test_an_already_verified_user_keeps_their_date(): void
    {
        $user = User::factory()->create(['email_verified_at' => '2024-01-01 00:00:00']);

        $this->artisan('user:verify', ['email' => $user->email])
            ->expectsOutput("{$user->email} is already verified.")
            ->assertSuccessful();

        $this->assertSame('2024-01-01 00:00:00', $user->fresh()->email_verified_at->toDateTimeString());
    }
}
