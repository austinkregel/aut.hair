<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\FakeCredentialShape;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\SimpleFakeCredentialGenerator;

/**
 * Asks for a touch on one of the keys that belong to the account signing in.
 *
 * The keys do not store the account, so the request has to name it with `email`. An
 * email with no keys gets made-up ones, always the same for that email, so the answer
 * does not tell a stranger who has an account here.
 *
 * Confirming a password with a key (the user is already known) keeps Laravel's rule
 * that the key must check a PIN: a touch alone signs in, it does not stand in for the
 * password.
 */
class SecurityKeyVerificationOptions extends GenerateVerificationOptions
{
    public function __construct(private Request $request) {}

    public function __invoke(?PasskeyUser $user = null): PublicKeyCredentialRequestOptions
    {
        if ($user !== null) {
            return parent::__invoke($user);
        }

        $email = $this->request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];

        return PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: Passkeys::relyingPartyId(),
            allowCredentials: $this->credentialsFor($email),
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
            timeout: Passkeys::timeout(),
        );
    }

    /**
     * Never empty: an empty list would let any registered key answer.
     */
    private function credentialsFor(string $email): array
    {
        $credentials = $this->allowCredentials(User::where('email', $email)->first());

        if ($credentials !== []) {
            return $credentials;
        }

        return (new SimpleFakeCredentialGenerator(
            secret: config('app.key'),
            shapes: [FakeCredentialShape::create(64)],
        ))->generate($this->request, Str::lower($email));
    }
}
