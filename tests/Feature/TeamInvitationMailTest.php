<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Mail\TeamInvitation;
use Tests\TestCase;

/**
 * The team invitation email renders, naming the team and carrying a signed
 * acceptance link. Mail::fake() in InviteTeamMemberTest never renders the view.
 */
class TeamInvitationMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_team_invitation_email_renders(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->currentTeam->forceFill(['name' => 'Invitation Test Team'])->save();

        $invitation = $user->currentTeam->teamInvitations()->create([
            'email' => 'test@example.com',
            'role' => 'admin',
        ]);

        $html = (new TeamInvitation($invitation))->render();

        $this->assertStringContainsString('You have been invited to join the Invitation Test Team team!', $html);
        $this->assertStringContainsString('/team-invitations/'.$invitation->id, $html);
        $this->assertStringContainsString('signature=', $html);
    }
}
