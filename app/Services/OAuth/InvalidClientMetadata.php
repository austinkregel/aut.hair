<?php

namespace App\Services\OAuth;

use InvalidArgumentException;

/**
 * Client metadata that cannot be registered, with the RFC 7591 §3.2.2 error code
 * (`invalid_redirect_uri` or `invalid_client_metadata`) and the metadata field
 * at fault, so each caller can render it in its own shape.
 */
class InvalidClientMetadata extends InvalidArgumentException
{
    public function __construct(
        public readonly string $error,
        public readonly string $field,
        string $description,
    ) {
        parent::__construct($description);
    }

    public static function metadata(string $field, string $description): self
    {
        return new self('invalid_client_metadata', $field, $description);
    }

    public static function redirectUri(string $field, string $description): self
    {
        return new self('invalid_redirect_uri', $field, $description);
    }
}
