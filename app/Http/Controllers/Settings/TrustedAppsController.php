<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\OAuthClient;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Chooses which apps skip the consent screen. Admin-only via OnlyHost.
 */
class TrustedAppsController extends Controller
{
    public function index(): Response
    {
        $teams = Team::pluck('name', 'id');

        return Inertia::render('Admin/TrustedApps', [
            'apps' => OAuthClient::query()
                ->where('revoked', false)
                ->where('personal_access_client', false)
                ->where('password_client', false)
                ->where('redirect', '!=', '')
                ->orderBy('name')
                ->get()
                ->map(fn (OAuthClient $client) => [
                    'id' => $client->id,
                    'name' => $client->name,
                    'redirect' => $client->redirect,
                    'team' => $teams->get($client->team_id),
                    'first_party' => $client->first_party,
                ]),
        ]);
    }

    public function update(Request $request, OAuthClient $client): RedirectResponse
    {
        $validated = $request->validate(['first_party' => ['required', 'boolean']]);

        $client->forceFill($validated)->save();

        return back();
    }
}
