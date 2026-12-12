<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\ChromeosDevice;
use App\Models\ChromeosDeviceToken;
use Illuminate\Database\Eloquent\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Read-only admin view of openFyde/ChromeOS devices that have signed in via the
 * GAIA flow, with their captured token references. Gated by the OnlyHost
 * middleware (config('auth.admin_emails')) — same as the rest of /user/admin.
 */
class ChromeosDeviceController extends Controller
{
    /**
     * How many of the most recently issued tokens a page shows, across all of its
     * devices together.
     */
    private const TOKENS_PER_PAGE = 20;

    public function __invoke(): Response
    {
        $devices = QueryBuilder::for(ChromeosDevice::class)
            ->allowedSorts(['id', 'last_seen_at', 'approved'])
            ->with(['user:id,name,email', 'team:id,name'])
            ->defaultSort('-last_seen_at')
            ->paginate()
            ->appends(request()->query());

        // One query for the page, not per device: an eager-load limit applies per
        // parent since Laravel 11.
        $tokens = ChromeosDeviceToken::query()
            ->whereIn('chromeos_device_id', $devices->pluck('id'))
            ->latest('issued_at')
            ->limit(self::TOKENS_PER_PAGE)
            ->get()
            ->groupBy('chromeos_device_id');

        foreach ($devices as $device) {
            $device->setRelation('tokens', new Collection($tokens->get($device->id, [])));
        }

        return Inertia::render('Admin/ChromeosDevices', [
            'devices' => $devices,
        ]);
    }
}
