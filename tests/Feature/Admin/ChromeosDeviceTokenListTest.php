<?php

namespace Tests\Feature\Admin;

use App\Models\ChromeosDevice;
use App\Models\ChromeosDeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The device admin page lists the 20 most recently issued tokens across all the
 * devices on the page, not 20 per device.
 */
class ChromeosDeviceTokenListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_lists_the_twenty_newest_tokens_across_its_devices(): void
    {
        config(['auth.admin_emails' => ['admin@aut.hair']]);
        $admin = User::factory()->create(['email' => 'admin@aut.hair']);

        $older = ChromeosDevice::factory()->create(['last_seen_at' => now()->subDay()]);
        $newer = ChromeosDevice::factory()->create(['last_seen_at' => now()]);

        // 15 tokens each, interleaved in time: the 20 newest are the last 10 of each device.
        // Whole seconds: the database drops microseconds.
        $start = now()->startOfSecond()->subHours(30);
        for ($i = 0; $i < 15; $i++) {
            ChromeosDeviceToken::factory()->create([
                'chromeos_device_id' => $older->id,
                'issued_at' => $start->copy()->addHours(2 * $i),
            ]);
            ChromeosDeviceToken::factory()->create([
                'chromeos_device_id' => $newer->id,
                'issued_at' => $start->copy()->addHours(2 * $i + 1),
            ]);
        }

        $cutoff = $start->copy()->addHours(10);

        $this->actingAs($admin)
            ->get(route('admin.chromeos-devices'))
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/ChromeosDevices')
                ->has('devices.data', 2)
                ->where('devices.data.0.id', $newer->id)
                ->has('devices.data.0.tokens', 10)
                ->where('devices.data.1.id', $older->id)
                ->has('devices.data.1.tokens', 10)
                ->where('devices.data.0.tokens', fn ($tokens) => collect($tokens)
                    ->every(fn ($token) => now()->parse($token['issued_at'])->greaterThanOrEqualTo($cutoff)))
                ->where('devices.data.1.tokens', fn ($tokens) => collect($tokens)
                    ->every(fn ($token) => now()->parse($token['issued_at'])->greaterThanOrEqualTo($cutoff)))
            );
    }
}
