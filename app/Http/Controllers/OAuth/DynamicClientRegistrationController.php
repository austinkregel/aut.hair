<?php

namespace App\Http\Controllers\OAuth;

use App\Actions\OAuth\SaveClient;
use App\Actions\OAuth\SavedClient;
use App\Http\Controllers\Controller;
use App\Http\Responses\OAuthErrorResponse;
use App\Models\OAuthClient;
use App\Services\OAuth\ClientMetadata;
use App\Services\OAuth\ClientMetadataRules;
use App\Services\OAuth\InvalidClientMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * OAuth 2.0 Dynamic Client Registration (RFC 7591) and its management protocol
 * (RFC 7592).
 *
 *  - store():   POST /api/oauth/register, behind an initial access token
 *               (AuthenticateInitialAccessToken). The new client belongs to the
 *               registering client's team and gets a registration access token.
 *  - show(), update(), destroy(): the client configuration endpoint
 *               /api/oauth/register/{client_id}, behind that registration access
 *               token. Only dynamically registered clients have one.
 *
 * What may be registered is ClientMetadataRules::dynamicRegistration().
 */
class DynamicClientRegistrationController extends Controller
{
    /** Fields RFC 7592 §2.2 forbids in an update request. */
    private const SERVER_ISSUED_FIELDS = [
        'registration_access_token',
        'registration_client_uri',
        'client_secret_expires_at',
        'client_id_issued_at',
    ];

    public function __construct(private readonly SaveClient $clients) {}

    public function store(Request $request): JsonResponse
    {
        /** @var OAuthClient $registeringClient */
        $registeringClient = $request->attributes->get('registering_client');

        try {
            $metadata = ClientMetadata::parse($request->json()->all(), ClientMetadataRules::dynamicRegistration());
        } catch (InvalidClientMetadata $e) {
            return OAuthErrorResponse::invalidMetadata($e);
        }

        $saved = $this->clients->create($metadata, (int) $registeringClient->team_id, withRegistrationAccessToken: true);

        return OAuthErrorResponse::noStore(
            new JsonResponse($this->clientInformation($saved, $saved->newRegistrationAccessToken), 201)
        );
    }

    public function show(Request $request, string $clientId): JsonResponse
    {
        $client = $this->registeredClient($request, $clientId);
        if ($client instanceof JsonResponse) {
            return $client;
        }

        return OAuthErrorResponse::noStore(new JsonResponse(
            $this->clientInformation(new SavedClient($client, null, null), $request->bearerToken())
        ));
    }

    public function update(Request $request, string $clientId): JsonResponse
    {
        $client = $this->registeredClient($request, $clientId);
        if ($client instanceof JsonResponse) {
            return $client;
        }

        $input = $request->json()->all();

        if (($input['client_id'] ?? null) !== (string) $client->getKey()) {
            return OAuthErrorResponse::invalidMetadata(InvalidClientMetadata::metadata(
                'client_id',
                'client_id is required and must match the client being updated.'
            ));
        }

        foreach (self::SERVER_ISSUED_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                return OAuthErrorResponse::invalidMetadata(InvalidClientMetadata::metadata(
                    $field,
                    "{$field} is issued by the server and may not be sent in an update."
                ));
            }
        }

        if (array_key_exists('client_secret', $input)
            && ! (is_string($input['client_secret']) && $client->confidential() && hash_equals((string) $client->secret, $input['client_secret']))) {
            return OAuthErrorResponse::invalidMetadata(InvalidClientMetadata::metadata(
                'client_secret',
                'client_secret does not match the secret issued to this client.'
            ));
        }

        try {
            $metadata = ClientMetadata::parse($input, ClientMetadataRules::dynamicRegistration());
        } catch (InvalidClientMetadata $e) {
            return OAuthErrorResponse::invalidMetadata($e);
        }

        $saved = $this->clients->update($client, $metadata);

        return OAuthErrorResponse::noStore(new JsonResponse(
            $this->clientInformation($saved, $request->bearerToken())
        ));
    }

    public function destroy(Request $request, string $clientId): JsonResponse|Response
    {
        $client = $this->registeredClient($request, $clientId);
        if ($client instanceof JsonResponse) {
            return $client;
        }

        $this->clients->revoke($client);

        return response()->noContent();
    }

    /**
     * The client the registration access token belongs to. A wrong token, an
     * unknown or revoked client, and a client that was not dynamically registered
     * all get the same 401 (RFC 7592 §2), so none can be told apart.
     */
    private function registeredClient(Request $request, string $clientId): OAuthClient|JsonResponse
    {
        $token = $request->bearerToken();

        $client = ctype_digit($clientId)
            ? OAuthClient::query()->whereKey($clientId)->where('revoked', false)->first()
            : null;

        if (! $token || ! $client || ! $client->hasRegistrationAccessToken($token)) {
            return OAuthErrorResponse::bearer(401, 'invalid_token', 'The registration access token is not valid for this client.');
        }

        return $client;
    }

    /**
     * The client information response (RFC 7591 §3.2.1, RFC 7592 §3).
     *
     * The registration access token is stored only as a hash, so reads and
     * updates return the token the caller just presented; it is not rotated.
     */
    private function clientInformation(SavedClient $saved, ?string $registrationAccessToken): array
    {
        $information = $saved->client->registrationMetadata();

        if ($saved->newSecret !== null) {
            $information['client_secret'] = $saved->newSecret;
        }

        $information['registration_access_token'] = $registrationAccessToken;
        $information['registration_client_uri'] = route('oauth.register.show', ['client_id' => $saved->client->getKey()]);

        return $information;
    }
}
