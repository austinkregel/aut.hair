<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BrowserSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_other_browser_sessions_can_be_logged_out(): void
    {
        $this->actingAs($user = User::factory()->create());

        $response = $this->delete('/user/other-browser-sessions', [
            'password' => 'password',
        ]);

        $response->assertSessionHasNoErrors();
    }

    public function test_the_profile_names_what_each_session_was_started_with(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();

        $expected = [
            'Sunday/0.1.0 (Linux x86_64)' => ['Linux', 'Sunday'],
            'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0' => ['Linux', 'Firefox'],
            // Only a client that calls itself Sunday is Sunday.
            'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0 Sunday/1' => ['Linux', 'Firefox'],
            'curl/8.5.0' => [null, null],
        ];
        foreach (array_keys($expected) as $i => $userAgent) {
            DB::table('sessions')->insert([
                'id' => "session-$i",
                'user_id' => $user->id,
                'ip_address' => '192.0.2.1',
                'user_agent' => $userAgent,
                'payload' => '',
                // The list has the latest first.
                'last_activity' => now()->subMinutes($i)->timestamp,
            ]);
        }

        $this->actingAs($user)->get('/user/profile')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($expected) {
                $page->component('Profile/Show')->has('sessions', count($expected));
                foreach (array_values($expected) as $i => [$platform, $browser]) {
                    $page->where("sessions.$i.agent.platform", $platform)
                        ->where("sessions.$i.agent.browser", $browser)
                        ->where("sessions.$i.agent.is_desktop", true);
                }
            });
    }
}
