<?php

namespace App\Actions\OAuth;

use App\Models\OAuthClient;

/**
 * A client that was just saved, with the credentials issued by that save. Each
 * credential is known in plain text only here, once.
 */
final class SavedClient
{
    public function __construct(
        public readonly OAuthClient $client,
        public readonly ?string $newSecret,
        public readonly ?string $newRegistrationAccessToken,
    ) {}
}
