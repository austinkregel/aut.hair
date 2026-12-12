<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Every Inertia page receives the signed-in user as auth.user, which is where the
 * Vue layouts and pages read it from.
 */
class SharedAuthUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_receive_the_signed_in_user_as_auth_user(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($user)
            ->get('/user/profile')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.id', $user->id)
                ->where('auth.user.current_team.id', $user->currentTeam->id)
                ->has('auth.user.all_teams')
                ->has('auth.user.profile_photo_url')
                ->missing('user')
                ->etc()
            );
    }
}
