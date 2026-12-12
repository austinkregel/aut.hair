<?php

namespace App\Models;

use Laravel\Passport\Client;

/**
 * An app that signs people in through aut.hair.
 */
class OAuthClient extends Client
{
    protected $casts = [
        'grant_types' => 'array',
        'scopes' => 'array',
        'personal_access_client' => 'bool',
        'password_client' => 'bool',
        'revoked' => 'bool',
        'first_party' => 'bool',
    ];

    /**
     * An administrator can mark an app as our own. Signing in to it then skips the
     * consent screen, which a device without a browser has no way to show.
     */
    public function skipsAuthorization(): bool
    {
        return (bool) $this->first_party;
    }
}
