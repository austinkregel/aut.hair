<?php

namespace Tests\Support;

/**
 * A U2F-style security key in software: touch only, no PIN, nothing stored on the key.
 * It answers WebAuthn options the way a browser would pass on a hardware key's reply.
 */
class SoftwareSecurityKey
{
    private const USER_PRESENT = 0x01;

    private const HAS_CREDENTIAL = 0x40;

    private readonly \OpenSSLAsymmetricKey $privateKey;

    private readonly string $id;

    public int $counter = 0;

    public function __construct(public string $origin)
    {
        $this->privateKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->id = random_bytes(64);
    }

    public function register(array $options): array
    {
        $point = openssl_pkey_get_details($this->privateKey)['ec'];
        // COSE key: EC2, ES256, P-256, x, y.
        $publicKey = "\xA5\x01\x02\x03\x26\x20\x01"
            ."\x21\x58\x20".str_pad($point['x'], 32, "\0", STR_PAD_LEFT)
            ."\x22\x58\x20".str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $authenticatorData = $this->authenticatorData($options['rp']['id'], self::USER_PRESENT | self::HAS_CREDENTIAL)
            .str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$publicKey;
        $attestation = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".chr(strlen($authenticatorData)).$authenticatorData;

        return $this->credential([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => self::encode($attestation),
            'transports' => ['usb'],
        ]);
    }

    public function signIn(array $options): array
    {
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $authenticatorData = $this->authenticatorData($options['rpId'], self::USER_PRESENT);
        openssl_sign($authenticatorData.hash('sha256', $clientData, true), $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($authenticatorData),
            'signature' => self::encode($signature),
            'userHandle' => null,
        ]);
    }

    public function id(): string
    {
        return self::encode($this->id);
    }

    private function credential(array $response): array
    {
        return [
            'id' => $this->id(),
            'rawId' => $this->id(),
            'type' => 'public-key',
            'response' => $response,
            'clientExtensionResults' => [],
        ];
    }

    private function authenticatorData(string $rpId, int $flags): string
    {
        return hash('sha256', $rpId, true).chr($flags).pack('N', ++$this->counter);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false]);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
