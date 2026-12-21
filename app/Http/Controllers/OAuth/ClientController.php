<?php

namespace App\Http\Controllers\OAuth;

use App\Actions\OAuth\SaveClient;
use App\Actions\OAuth\SavedClient;
use App\Http\Controllers\Controller;
use App\Models\OAuthClient;
use App\Services\OAuth\ClientMetadata;
use App\Services\OAuth\ClientMetadataRules;
use App\Services\OAuth\InvalidClientMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client;

/**
 * The dashboard's client API (/oauth/clients). Requests and responses use RFC
 * 7591 client metadata (client_name, redirect_uris, grant_types, scope,
 * token_endpoint_auth_method, ...), the same as /api/oauth/register, plus
 * `team_id` to pick which of the user's teams is managed.
 *
 * Errors stay Laravel 422 validation errors keyed by metadata field, so the form
 * can show them next to the field.
 */
class ClientController extends Controller
{
    public function __construct(protected SaveClient $clients) {}

    public function forUser(Request $request)
    {
        $team = $this->currentTeam($request);
        Gate::authorize('viewAny', [Client::class, $team]);

        return OAuthClient::query()
            ->where('team_id', $team?->id)
            ->where('revoked', false)
            ->orderByDesc('id')
            ->get()
            ->map(fn (OAuthClient $client) => $this->present(new SavedClient($client, null, null)));
    }

    public function store(Request $request): JsonResponse
    {
        $team = $this->currentTeam($request);
        Gate::authorize('create', [Client::class, $team]);

        if (! $team) {
            // Only a team's members can sign in through a client (CheckOAuthTeamAccess).
            throw ValidationException::withMessages(['team_id' => 'Create or join a team before adding a client.']);
        }

        $saved = $this->clients->create($this->metadata($request), $team->id, withRegistrationAccessToken: false);

        return new JsonResponse($this->present($saved), 201);
    }

    public function update(Request $request, $clientId): JsonResponse
    {
        $team = $this->currentTeam($request);
        $client = OAuthClient::findOrFail($clientId);

        Gate::authorize('update', [$client, $team]);

        $saved = $this->clients->update($client, $this->metadata($request));

        return new JsonResponse($this->present($saved));
    }

    public function destroy(Request $request, $clientId)
    {
        $team = $this->currentTeam($request);
        $client = OAuthClient::findOrFail($clientId);

        Gate::authorize('delete', [$client, $team]);

        $this->clients->revoke($client);

        return response()->noContent();
    }

    private function metadata(Request $request): ClientMetadata
    {
        try {
            return ClientMetadata::parse($request->all(), ClientMetadataRules::teamOwner());
        } catch (InvalidClientMetadata $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    /**
     * RFC 7591 metadata plus what the dashboard shows. A secret appears only in
     * the response of the save that issued it.
     */
    private function present(SavedClient $saved): array
    {
        $client = $saved->client;

        $data = $client->registrationMetadata() + [
            'team_id' => $client->team_id,
            'first_party' => (bool) $client->first_party,
            'created_at' => $client->created_at?->toISOString(),
            'updated_at' => $client->updated_at?->toISOString(),
        ];

        if ($saved->newSecret !== null) {
            $data['client_secret'] = $saved->newSecret;
        }

        return $data;
    }

    protected function currentTeam(Request $request)
    {
        $user = $request->user();

        $requestedTeamId = $request->input('team_id');

        if ($requestedTeamId && $user) {
            $team = $user->allTeams()->firstWhere('id', (int) $requestedTeamId);
            if ($team) {
                return $team;
            }
        }

        return $user?->currentTeam ?? $user?->allTeams()->first();
    }
}
