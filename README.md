# Aut.hair (Auth-Air)

Aut.hair is an OAuth2 server and client for authenticating multiple social accounts (multiple from a single platform, and multiple platforms) to a single user record.

## Features

### Authentication & Authorization
- **OAuth2 Server** via [Laravel Passport](https://laravel.com/docs/12.x/passport)
- **OAuth2 Client** via [Laravel Socialite](https://laravel.com/docs/12.x/socialite)
- **OpenID Connect Core 1.0** compliant implementation
  - Authorization Code flow with PKCE (S256 required)
  - Refresh token support
  - ID token signing with RS256
  - UserInfo endpoint
  - Token revocation (RFC 7009)
  - End session/logout support
  - Discovery endpoint (`/.well-known/openid-configuration`)
  - Dynamic client registration (RFC 7591) and client management (RFC 7592)
- **2FA** via [Laravel Jetstream](https://jetstream.laravel.com/features/two-factor-authentication.html)
- **Security keys** (WebAuthn, including older U2F-only keys): sign in with an email and a touch
- Toggleable user registration and login
- LDAP/Active Directory integration (WIP) via [LdapRecord](https://ldaprecord.com/)

### User Management
- User profile management
- User account linking (multiple social accounts per user)
- User account unlinking
- Teams & team invites
- Basic team permissions

### Additional Features
- Install and enable new social providers via web panel (recommended for exploration/initial setup only)
- Queue management via [Laravel Horizon](https://laravel.com/docs/12.x/horizon)
- WebSocket support via [Laravel Reverb](https://laravel.com/docs/12.x/reverb)

## Tech Stack

- **Backend**: Laravel 12.x, PHP 8.2+
- **Frontend**: Vue 3, Inertia.js, Vite
- **Styling**: Tailwind CSS
- **Queue**: Laravel Horizon with Redis
- **WebSockets**: Laravel Reverb

## Prerequisites

Aut.hair is built with Laravel Sail and can be hosted on any server that meets the following requirements:

- PHP ^8.2
- Composer
- Node.js ^20.19 or >= 22.12 (the Docker image uses 22)
- NPM
- MySQL >= 8.0 (or MariaDB equivalent; technically optional if configured for SQLite)
- Redis (optional, but recommended for queues and caching)
- LDAP/Active Directory server (optional, still WIP)

## Installation

### Via Laravel Sail (Recommended)

On a *nix system, you can use the following commands to install dependencies and set up Docker:

```bash
# Start the Docker containers (will auto-install composer dependencies if vendor is missing)
bin/sail up -d

# Install Node.js dependencies
npm ci

# Build frontend assets
npm run build
```

The `bin/sail` command will detect if `vendor` is missing and will install composer dependencies. It will then forward the `up -d` command to docker compose to start the stack.

**Note**: Make sure to copy `.env.example` to `.env` and configure your environment variables before starting.

### Via Docker Container

If you don't want to use Sail, you can also start the Docker container with the following command:

```bash
docker run -d --name aut-hair -p 80:8000 -v /-/aut.hair/.env:/var/www/html/.env ghcr.io/austinkregel/aut.hair:latest php artisan serve --host=0.0.0.0 --port=8000
```

**Note**: You'll need to create an `.env` file with the necessary environment variables.

Release images are tagged with their version (for example `ghcr.io/austinkregel/aut.hair:v1.8.1`), with their short commit, and with `latest`. Use a version to stay on a known release.

Started without a command, the container runs the pending database migrations before it serves anything, so upgrading is a matter of starting the new image. If a migration fails, or the database isn't reachable yet, the container stops with an error; give it a restart policy such as `--restart on-failure` so that it tries again. Started with a command, as above, it leaves the database alone: run `php artisan migrate --force` yourself.

### Post-Installation

After installation, you may need to run:

```bash
# Generate application key (if not already set)
bin/sail artisan key:generate

# Run database migrations (the container also runs them when it starts)
bin/sail artisan migrate

# Install Passport (OAuth2 server)
bin/sail artisan passport:install
```

## Development

### Running the Development Server

```bash
# Start all services
bin/sail up -d

# Run frontend dev server with hot reload
npm run dev
```

### Running Tests

```bash
# Run all tests
PHPUNIT_DISABLE_RESULT_CACHE=1 bin/sail phpunit

# Run specific test
PHPUNIT_DISABLE_RESULT_CACHE=1 bin/sail phpunit --filter TestName
```

### Building for Production

```bash
npm run build
```

This builds the client assets into `public/build`.

## Configuration

Key configuration areas:

- **OAuth2/OpenID Connect**: Configure clients, scopes, and endpoints in the admin panel
- **Social Providers**: Install and configure social authentication providers via the web panel
- **LDAP**: Configure in `config/ldap.php` (WIP)
- **Queue**: Configure Horizon dashboard and workers
- **WebSockets**: Configure in `config/reverb.php`

## Security keys

People add and remove hardware keys under Profile → Security Keys. Both need the account
password. A key signs in with the account's email and a touch: no password, PIN or
two-factor code is asked for, so whoever holds the key can sign in as its owner. That
also lets U2F-only keys, which have no PIN, work.

Keys are tied to the host in `APP_URL`, and answers are accepted only from that exact
address. Changing the host means registering every key again. Browsers allow security
keys only over HTTPS or on `localhost`.

The login page has no security key button. Signing in with a key is for clients that make
the requests themselves, such as a device without a browser:

1. Open the app's sign-in address and follow the redirects to `/login`, keeping cookies.
2. `GET /passkeys/login/options?email=<email>` returns `options`: a challenge and the keys
   that may answer it. An email with no keys gets made-up ones, so the answer does not
   show who has an account.
3. Have the key sign the challenge, with `APP_URL` as the origin.
4. `POST /passkeys/login` with `{"credential": ...}` as JSON, and the `XSRF-TOKEN` cookie's
   URL-decoded value in the `X-XSRF-TOKEN` header. The answer is `{"redirect": ...}`.
5. Follow that address back to the app.

`tests/Feature/TrustedAppsTest.php` runs this from start to finish.

Profile → Browser Sessions names a client by its `User-Agent`. To show a client that is
not a browser by name, add it to `app/Services/Agent.php`.

## Trusted apps

Signing in to an app normally stops at the "Authorize your account" screen. An
administrator (an email listed in `ADMIN_EMAIL_ADDRESSES`) can mark an app as trusted at
`/user/admin/trusted-apps` to skip it, which a device without a browser needs. A person
still has to belong to a team with access to the app. Changing a trusted app's redirect
address removes the trust.

## Dynamic client registration (RFC 7591 / RFC 7592)

A deploy tool can create and remove OAuth clients with the standard protocol, the same way
it would at Keycloak or Ory Hydra. Discovery advertises it as `registration_endpoint`.

1. **Get an initial access token.** In the dashboard, create a client for the team that
   should own the registered apps. Give it the Client Credentials grant and the
   `client-registration` scope; the registration endpoint refuses a token held by a client
   that does not have that scope itself. Mint a token for it with that scope under machine
   tokens, or request one at `/oauth/token`. Only the team's owner can mint a
   `client-registration` token under machine tokens; other members get `403 access_denied`
   and can still mint the client's other scopes. That token is the initial access token.
   It expires an hour after it is issued, like every client-credentials token. Revoke it
   there when you're done with it.
2. **Register.** `POST /api/oauth/register` with `Authorization: Bearer <initial access token>`
   and RFC 7591 metadata as JSON:

   ```json
   {
     "client_name": "Grafana",
     "redirect_uris": ["https://grafana.example.com/login/generic_oauth"],
     "post_logout_redirect_uris": ["https://grafana.example.com/"],
     "grant_types": ["authorization_code", "refresh_token"],
     "scope": "openid profile email",
     "token_endpoint_auth_method": "client_secret_basic"
   }
   ```

   The `201` response returns `client_id`, `client_secret` (shown only here),
   `registration_access_token` and `registration_client_uri`.
3. **Manage.** `GET`, `PUT` or `DELETE` the `registration_client_uri` with
   `Authorization: Bearer <registration access token>`. A `PUT` replaces all of the
   metadata and must include `client_id`. A `PUT` that removes any scope revokes every
   access and refresh token the client holds, so its users sign in again with the scopes
   it has. A `DELETE` revokes the client, the same as deleting it in the dashboard. A
   revoked client cannot get or refresh tokens, and endpoints behind `auth:api` (such as
   userinfo) reject the tokens it was issued. Machine endpoints (`machine-info`,
   `forward-auth/apps`) accept its client-credentials tokens until they expire.

The registration endpoint and the `registration_client_uri` endpoints share a limit of 30
requests a minute per IP address; past it they answer `429`.

Rules for registered clients:

- The client belongs to the team of the client that holds the initial access token. A
  request cannot choose another team.
- Scopes: `openid`, `name`, `profile`, `email`, `address` and `offline_access`. With no
  `scope`, it gets the first five. Grants: `authorization_code` (the default),
  `refresh_token` and `client_credentials`.
- The client gets only the scopes it registered. Asking `/oauth/token` for any other scope,
  with client credentials or with a sign-in code, gets `400 invalid_scope`.
- `offline_access` is accepted for clients written for other providers. Every
  authorization-code sign-in returns a refresh token, whether or not the app asked for
  `offline_access`.
- Redirect URIs must use `https`; plain `http` is accepted only for `localhost`,
  `127.0.0.1` and `[::1]`. No fragments, and no commas, because Passport stores the list
  comma-separated. No user name or password, whitespace, control characters or
  backslashes, which browsers read differently from the server.
- `token_endpoint_auth_method` is `client_secret_basic` (the default), `client_secret_post`
  or `none` for a public PKCE client. Public clients cannot use `client_credentials`.
- Without a `client_name`, the client is named after the host of its first redirect URI
  (`grafana.example.com`). A client with no redirect URIs must send a name.
- A registered client is never trusted (see Trusted apps). Other metadata, such as
  `logo_uri`, is ignored and left out of the response.
- Bad metadata gets `400` with `invalid_redirect_uri` or `invalid_client_metadata`. A bad
  token gets `401 invalid_token` or `403 insufficient_scope`.

The dashboard's client API, `/oauth/clients`, uses the same metadata names. A team owner
there may also assign any scope aut.hair knows. A client created there is not limited to
its scopes at `/oauth/token`, so saving it with fewer scopes leaves its tokens as they are.
Saving a dynamically registered client there with fewer scopes revokes its access and
refresh tokens, the same as a `PUT` to its `registration_client_uri`.

## Forward Auth (protecting containerized apps)

aut.hair can protect any containerized app behind a reverse proxy without the app
knowing anything about authentication — the Authentik "outpost" model. The proxy
(Traefik `forwardAuth`, nginx `auth_request`, Caddy `forward_auth`) calls aut.hair
on every request; aut.hair answers `200` (with the identity headers below), `302` to
login, or `403`. The endpoint and header names match Authentik's
nginx outpost, so an existing `forwardAuth` config only needs its address repointed.

Verify endpoint: `GET /outpost.goauthentik.io/auth/nginx`

### Identity headers

| Header | Value |
| --- | --- |
| `X-authentik-username` | The user's email address |
| `X-authentik-email` | The same email address |
| `X-authentik-groups` | Ids of the user's teams that give access to this app, joined with `\|` |

They are sent only with a `200`, and only for a verified email address. Users can change
their own email, so until they verify the new one they get a `403` from every protected
app. Without that check, they could enter someone else's address and be signed in as them.

The `403` names the page to verify on, `/email/verify` on aut.hair. Traefik shows that
message; nginx's `auth_request` shows its own 403 page instead.

### Verifying users without working mail

Verification normally happens through an emailed link. If aut.hair can't send mail,
people who register on the web or change their email stay unverified. Changing the email
back does not undo it. Users created with `make:user` start out verified.

Once you have checked that an address belongs to the person using it, verify it yourself:

```bash
bin/sail artisan user:verify someone@example.com
```

Before upgrading from a release without this check, list the users it will refuse:

```bash
bin/sail artisan tinker --execute="echo App\Models\User::whereNull('email_verified_at')->pluck('email')->implode(PHP_EOL);"
```

### Deployment posture (read this first)

**Point the proxy's forward-auth address at aut.hair's _internal_ address, and do
NOT route `/outpost.goauthentik.io/` on aut.hair's _public_ ingress.** This is how
Authentik's own outpost is meant to be deployed: the auth endpoint is reachable only
from the proxy on the internal network, never from the internet.

The endpoint lives in the same Laravel app that serves the public UI/OIDC endpoints,
so if aut.hair is published at (say) `auth.example.com`, the path also exists at
`https://auth.example.com/outpost.goauthentik.io/auth/nginx`. Keep it off the public
router:

- **Traefik forward-auth address → internal service** (aut.hair listens on `8000`):

  ```
  # homelab-in-a-box: set the forward_auth_address Setting
  http://aut-hair:8000/outpost.goauthentik.io/auth/nginx
  ```

- **Block the path on aut.hair's own public router** so the internet can't reach it.
  Add a higher-priority router for the `/outpost.goauthentik.io/` prefix that is
  restricted to internal callers (external hits get 403), while the internal address
  above is unaffected:

  ```yaml
  # Traefik dynamic config for the aut.hair public entrypoint
  http:
    routers:
      authair-forward-auth-deny:
        rule: "Host(`auth.example.com`) && PathPrefix(`/outpost.goauthentik.io/`)"
        priority: 100            # higher than the main aut.hair router
        entryPoints: [websecure]
        service: authair
        middlewares: [internal-only]
        tls: { certResolver: letsencrypt }
    middlewares:
      internal-only:
        ipAllowList:
          sourceRange: ["10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16"]
  ```

If you cannot keep it off the public ingress, set a **shared secret**
(`FORWARD_AUTH_SHARED_SECRET`) and have the proxy inject it as `X-Forward-Auth-Secret`
via a `headers.customRequestHeaders` middleware (which overwrites any client-supplied
value). aut.hair rejects any request lacking the exact secret before any other logic.

Defense-in-depth already in the app: the discovery subnet gate and rate limit key off
the real socket peer (`REMOTE_ADDR`), not the spoofable `X-Forwarded-For`.

### SSO cookie

Set `SESSION_DOMAIN=.example.com` so one aut.hair login is visible on every protected
subdomain — the shared parent-domain cookie is the SSO mechanism, so no per-app
callback is needed. All protected apps must therefore be subdomains of the aut.hair
parent domain. Set `SESSION_SECURE_COOKIE=true`.

### Registering apps

Apps are matched by hostname (`ProxyApp`), and access is granted per-app to an owner
team plus any explicitly allowed teams. There are three ways an app gets registered:

- **Deploy-time push** — `POST /api/forward-auth/apps` (client-credentials token with
  the `forward-auth` scope) upserts an app by host. Intended for a trusted deploy
  pipeline (e.g. homelab-in-a-box).
- **First-contact discovery** — an unknown host seen at the verify endpoint is
  auto-registered as `pending` (from a trusted subnet only, rate-limited) and surfaced
  for approval. It fails closed until approved.
- **Approval** — an admin (`OnlyHost`) approves a pending app, assigning the owner and
  allow-list, at which point it goes live.

Only an `approved` + `enabled` app whose owner/allow-list intersects the user's teams
returns `200`, and only if the user's email is verified. See `config/forward-auth.php` for all knobs.