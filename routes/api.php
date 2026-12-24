<?php

use App\Http\Controllers\ForwardAuth\ForwardAuthAppController;
use App\Http\Controllers\ClientPermissionsController;
use App\Http\Controllers\MachineInfoController;
use App\Http\Controllers\OAuth\DynamicClientRegistrationController;
use App\Http\Middleware\AuthenticateInitialAccessToken;
use App\Http\Controllers\SeedReleaseController;
use App\Http\Controllers\UserinfoController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware('auth:api')->get('userinfo', UserinfoController::class)->name('oidc.userinfo');

// Per-client entitlement + permissions for the token's bearer. Takes no
// parameters: the access token names both the user and the client, so a relying
// party can only ask about itself. See ClientPermissionsController.
Route::middleware('auth:api')
    ->get('client-permissions', ClientPermissionsController::class)
    ->name('oidc.client_permissions');

// Releases the user's sync-chain seed (creating it on first use). Gated by the
// `sync` scope. The seed is the identity for self-hosted, client-side-encrypted
// browser/OS sync; aut.hair gates its release, not the sync wire itself.
Route::middleware('auth:api')->post('sync-seed', SeedReleaseController::class)->name('sync.seed');

Route::middleware(\Laravel\Passport\Http\Middleware\CheckClientCredentials::class)
    ->get('machine-info', MachineInfoController::class)
    ->name('oidc.machine_info');

// OAuth 2.0 Dynamic Client Registration, limited per IP address by the
// `oauth-register` rate limiter (RouteServiceProvider). A request is counted
// before AuthenticateInitialAccessToken or the controller checks its token.
Route::middleware('throttle:oauth-register')->group(function () {
    // Registration (RFC 7591). The caller presents an initial access token: a
    // client_credentials token carrying the `client-registration` scope.
    // Registered clients belong to the caller's team.
    Route::post('oauth/register', [DynamicClientRegistrationController::class, 'store'])
        ->middleware(['oidc.blacklist', AuthenticateInitialAccessToken::class])
        ->name('oauth.register');

    // Client configuration endpoint (RFC 7592), authorized by the registration
    // access token returned at registration.
    Route::get('oauth/register/{client_id}', [DynamicClientRegistrationController::class, 'show'])
        ->name('oauth.register.show');
    Route::put('oauth/register/{client_id}', [DynamicClientRegistrationController::class, 'update'])
        ->name('oauth.register.update');
    Route::delete('oauth/register/{client_id}', [DynamicClientRegistrationController::class, 'destroy'])
        ->name('oauth.register.destroy');
});

// Deploy-time forward-auth registration (Option A). A trusted machine (e.g.
// homelab-in-a-box) upserts a protected app with a client_credentials token that
// carries the `forward-auth` scope.
Route::middleware(\Laravel\Passport\Http\Middleware\CheckClientCredentials::class.':forward-auth')
    ->post('forward-auth/apps', [ForwardAuthAppController::class, 'store'])
    ->name('forward-auth.apps.store');
