<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columns for OAuth 2.0 Dynamic Client Registration (RFC 7591 / RFC 7592).
 *
 *  - registration_access_token: SHA-256 of the bearer token a dynamically
 *    registered client uses to read, update or delete its own registration
 *    (RFC 7592). Null for clients created any other way, which therefore have
 *    no client configuration endpoint.
 *  - token_endpoint_auth_method: client_secret_basic or client_secret_post, as
 *    registered. Public clients ("none") are the ones without a secret, so that
 *    value is never stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->string('registration_access_token', 64)->nullable()->unique();
            $table->string('token_endpoint_auth_method', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropUnique(['registration_access_token']);
            $table->dropColumn(['registration_access_token', 'token_endpoint_auth_method']);
        });
    }
};
