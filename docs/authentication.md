# Authentication

**The API accepts exactly one credential: an OAuth2 bearer token.** How a
caller gets one depends on who it is:

| Caller | How it gets a token |
|---|---|
| a service (e.g. an onboarding app) | `client_credentials` at `POST /oauth/token` |
| a human, through an app | SAML (production) or LDAP (dev/fallback) login, then `authorization_code` + PKCE |

The human login creates a short-lived **login session**
([`SessionGuard`](../src/Auth/SessionGuard.php)), but only for the handshake:
`/oauth/authorize` reads it to know whom to issue the code for. The kernel never
accepts the session cookie as an API credential. A browser never sends a bearer
token on its own, so cross-site request forgery against the API isn't possible,
and there are no CSRF tokens.

**Resolution vs. enforcement are separate.** The Kernel *resolves* the identity
from the bearer token and attaches it to the request as the `identity`
attribute. Requiring it is a [policy](authorization.md) decision. Routes are
deny-by-default: without `#[AllowAnonymous]`, a route needs a valid token
(`401` with `WWW-Authenticate: Bearer` otherwise).

## The Identity

Both surfaces produce an [`Identity`](../src/Auth/Identity.php) — a plain value
object:

```php
new Identity(
    id: 'devuser',
    type: Identity::TYPE_USER,     // or TYPE_CLIENT for inward services
    displayName: 'Dev User',
    roles: ['admin'],
    attributes: ['email' => 'dev@example.test'],
    provider: 'ldap',
);
```

Helpers: `hasRole($role)`, `attribute($name)` (first value of a multi-valued
attribute), `toArray()`/`fromArray()` (used to store it in the session).

In a handler, declare it as a parameter, or ask the base class:

```php
public function mine(Identity $identity): array { ... }  // 401 if nobody is signed in
$identity = $this->identity();                           // ?Identity
```

In a policy: `$request->attribute('identity')`. The identity's `roles` are the
**current** ones from the org tree, not the ones from login (see
[Position-based roles](authorization.md#position-based-roles)).

## Outward login (the Login module)

[`LoginWebservice`](../src/Modules/Login/LoginWebservice.php) is mounted at
`/login`. It stays thin — provider selection lives in
[`AuthManager`](../src/Auth/AuthManager.php), session handling in `SessionGuard`,
and the SAML/LDAP mechanics in the providers.

| Route | Purpose |
|---|---|
| `GET /login` | begin login with the **default** provider |
| `GET /login/{provider}` | begin login with a named provider (`ldap`, `saml`) |
| `POST /login/{provider}/callback` | complete login (LDAP form / SAML ACS) → establish the login session |
| `POST /login/logout` | end the login session |
| `GET /login/logout?client_id=…&post_logout_redirect_uri=…` | same, for a front-end navigating here top-level; redirects back if the URI is registered for the client |
| `GET /login/whoami` | the bearer token's identity (401 if none) |
| `GET /login/saml/metadata` | this service's SAML SP metadata, to register it at the IdP |

On success the callback calls `SessionGuard::login($identity)`, which rotates the
session id and stores the identity. If the login started from `/oauth/authorize`
(`return_to`), it redirects back there and the code is issued. Otherwise it
returns the identity as JSON. Either way, calling the API needs a token.

The JSON identity is a reduced view (`id`, `type`, `display_name`, `roles`,
`provider`). Raw directory attributes stay on the server.

### Login session lifetime, lockout

- **Timeouts.** A login session ends after `session.idle_timeout` seconds
  without a request (default 30 min) and `session.absolute_timeout` seconds
  after login (default 8 h), whatever the cookie says. After that,
  `/oauth/authorize` sends the user to log in again.
- **Lockout.** Failed logins are counted per account and per client address
  (`security.throttle.limits.login`). Past the limit, the callback answers
  `429` with `Retry-After`, even for the right password, until the window ends.
  The counters live in the `auth_throttle` table, so run `php bin/console migrate`.
- **SAML binding.** The SAML response must answer the AuthnRequest this
  browser started (InResponseTo). Its ID travels in a short-lived cookie
  (`bapersbw_saml_request`, `SameSite=None; Secure` on HTTPS), because the IdP
  posts the response cross-site and the `SameSite=Lax` session cookie isn't sent
  with that POST. A response the browser didn't ask for, such as one planted by
  a third party to log you into *their* account, is rejected.
- **Redirects.** `return_to` / `RelayState` must be a same-origin path. `//host`,
  backslashes and control characters (browsers strip tabs from URLs) are
  refused, and the login then answers with JSON instead of redirecting.
- **Roles.** Login keeps the provider's roles (LDAP `memberOf`, SAML
  `attribute_map.roles`, or the fake user's `roles`). If the identity carries a
  `posting_id` attribute, roles are instead read from the org tree on every API
  request (see [authorization.md](authorization.md)).

See [security.md](security.md) for how these map to the BSI requirements.

### Configuration

[`config/config.php`](../config/config.php) → `auth`:

```php
'auth' => [
    'default' => 'saml',            // provider for GET /login (dev overlay: 'ldap')
    'enabled' => ['saml'],          // providers that may be used at all

    'ldap' => [ /* see below */ ],
    'saml' => [ /* see below */ ],
],
```

`default` is what makes **SAML the production default and LDAP the
dev/fallback login**: one config value, no code change.

### LDAP ([`LdapLoginProvider`](../src/Auth/LdapLoginProvider.php))

Credential-based. Two modes, chosen by config:

```php
'ldap' => [
    // DEV ONLY (set it in config.local.php): authenticate against these users,
    // no LDAP server needed. The production baseline has 'fake' => false.
    'fake'  => true,
    'users' => [
        'devuser' => [
            'password'     => 'secret',           // plain, or a password_hash() string
            'display_name' => 'Dev User',
            'roles'        => ['admin'],
            'attributes'   => ['email' => 'dev@example.test'],
        ],
    ],

    // REAL LDAP (when 'fake' => false), via ext-ldap. Must be encrypted:
    // ldaps:// or StartTLS; plain ldap:// without StartTLS is refused.
    'host'       => 'ldaps://ldap.example.com', // or ldap://… with start_tls
    'port'       => 636,                         // 389 with start_tls
    'start_tls'  => false,                       // true to upgrade a 389 connection to TLS
    'bind_dn'    => '',                          // service account for the DN lookup (empty = anonymous)
    'bind_password' => '',
    'base_dn'    => 'ou=people,dc=example,dc=com', // where users are searched
    'user_attribute' => 'uid',                   // AD: 'sAMAccountName'
    'attributes' => ['cn', 'mail', 'memberOf'], // optional: read after the user's bind
    'timeout'    => 5,                           // network timeout (seconds)
],
```

`initiate()` renders the `ldap-login` view (`resources/views/ldap-login/`), a
form that POSTs to the callback. To restyle it, copy that directory into one of
the `views.paths` directories and edit the copy. See
[Server-rendered pages](#server-rendered-pages) for how views work.
`complete()` reads `username`/`password` and verifies them. You can also POST
credentials straight to `/login/ldap/callback` and skip the form; that only
establishes the login session, and the API still wants a token:

```bash
curl -c jar -X POST -d 'username=devuser&password=secret' \
     http://localhost:8080/login/ldap/callback
```

Real-LDAP config keys:

- **`base_dn` / `user_attribute`**: the user's entry is searched under
  `base_dn` by `(user_attribute=<username>)` (escaped), and the bind then uses
  the DN that was found. Active Directory: `user_attribute => 'sAMAccountName'`.
- **`start_tls`** — `true` upgrades a port-389 connection to TLS before binding;
  alternatively use `ldaps://` + port 636 and leave this false. One of the two is
  required.
- **`bind_dn` / `bind_password`** — a service account for the DN lookup, for
  directories that don't allow anonymous search.
- **`attributes`**: read from the user's entry after a successful bind;
  `cn` → display name, `memberOf` → roles. Binary values (e.g. `objectGUID`)
  are stored base64-encoded. Omit to skip.

Every failed bind returns the same generic **401 "Invalid credentials."** to the
client, but the *real* reason is logged at `warning`:

- `LDAP (fake mode) auth failed: …` — you're still in `fake => true` mode (it
  never contacted the directory); set `fake => false` to use real LDAP.
- `LDAP bind failed for <dn>: <error> <diagnostic>` — the directory rejected it;
  the error text distinguishes bad credentials (AD subcode `52e`), a disabled
  or expired account (`533`, `701`, `773`), or connectivity/TLS.
- `LDAP: no entry found for uid …` / `LDAP lookup bind failed` — the user
  doesn't exist under `base_dn`, or the service account can't search.

### SAML ([`SamlLoginProvider`](../src/Auth/SamlLoginProvider.php))

Redirect-based, backed by `onelogin/php-saml`. `initiate()` redirects to the IdP
with an AuthnRequest; `/login/saml/callback` is the ACS endpoint that processes
the SAMLResponse. The onelogin settings pass straight through from config:

```php
'saml' => [
    'attribute_map' => [                 // optional; map SAML attrs → identity
        'display_name' => ['displayName', 'cn'],
        'roles'        => ['memberOf', 'groups'],
    ],
    'settings' => [                      // onelogin/php-saml settings, verbatim
        'strict' => true,
        'sp'  => [ 'entityId' => '...', 'assertionConsumerService' => ['url' => '.../login/saml/callback'] ],
        'idp' => [ 'entityId' => '...', 'singleSignOnService' => ['url' => '...'], 'x509cert' => '...' ],
    ],
],
```

Until the IdP settings are filled in, the SAML flow answers 500; the reason
("SAML is not correctly configured: …") is in the log, and in the response
only with `debug => true`.

### Server-rendered pages

The few HTML pages the service renders itself go through `bapersbw\Http\View`
(available from the container). A view is a directory with `page.html` and
optional `page.css` / `page.js`:

```php
return $view->render($request, 'ldap-login', [
    'action' => $request->url('/login/ldap/callback'),
    'return_to' => $returnTo,
], ['form-action' => "'self'"]);
```

- `{{key}}` placeholders are replaced with the values, always HTML-escaped.
- `{{assets}}` is always set to the URL of `public/assets/`, in `page.html` and
  `page.css`. Put images, fonts and shared stylesheets there; the web server
  serves them directly:

  ```html
  <img src="{{assets}}/logo.svg" alt="Logo">
  <link rel="stylesheet" href="{{assets}}/brand.css">
  ```

  ```css
  body { background: url({{assets}}/bg.png); }
  ```

  The URL is right even when `base_path` names `index.php`.
- `{{css}}` and `{{js}}` are reserved. `page.css` and `page.js` are inlined there,
  inside the page's single `<style>` and `<script>` tag, and allowed by sha256
  hash in the CSP. Line endings are converted to LF first, as the browser does.
- The default CSP allows images (`'self' data:`), fonts and stylesheets from this
  site only. Scripts run only from `page.js`. Inline `style=""` attributes,
  other inline code and anything from other sites are blocked. The fourth
  argument of `render()` adds or overrides directives.
- `views.paths` directories are searched before `resources/views`. The first
  one that has `<name>/page.html` supplies all three files.

## Inward OAuth2 (DB-backed)

The service is an OAuth2 **authorization server + resource server**, with real,
database-stored, **short-lived** access tokens. Three grants are supported:

| Grant | For | Token represents |
|---|---|---|
| `authorization_code` (+ PKCE, refresh) | an app acting for a logged-in **user** | the user |
| `client_credentials` | a service acting as **itself** | the client |
| `refresh_token` | renewing without re-authorizing | (same as the code's user) |

A token identifies the principal **and** carries the **scopes** its client was
granted. The user's roles say what the *person* may do; the scopes say which
modules the *app* may call (see [Scopes](#scopes-which-modules-an-app-may-call)).

Pieces:

- [`OAuthWebservice`](../src/Modules/OAuth/OAuthWebservice.php): `GET /oauth/authorize`,
  `POST /oauth/token` and `POST /oauth/revoke`.
- [`TokenStore`](../src/Auth/TokenStore.php) — the server core: clients, codes,
  access + refresh tokens. Everything is stored only as a SHA-256 **hash**;
  `expires_at` is a unix timestamp; `identity` is the principal's JSON.
- [`TokenGuard`](../src/Auth/TokenGuard.php) — the resource server: resolves a
  bearer access token to its identity.
- Migrations under [`Modules/OAuth/Migrations/`](../src/Modules/OAuth/Migrations/)
  own the `oauth_clients`, `oauth_tokens`, `oauth_auth_codes` and
  `oauth_refresh_tokens` tables (the access-token table has a self-purging trigger).

### Configuration & client registration

```php
'oauth2' => [
    'ttl' => 900,             // access token lifetime (seconds)
    'code_ttl' => 300,        // authorization code lifetime
    'refresh_ttl' => 1209600, // maximum login lifetime via refresh tokens (14 days)
    'require_module_scope' => true, // a token needs the module's scope to call it
],
```

Run `php bin/console migrate`, then register a client with the scopes it needs
(`--scopes=…`, comma-separated module names; without it the client can call no
module). Two kinds:

**Confidential** — a server-side client that can keep a secret (shown once,
stored hashed). Can use any grant.

```bash
php bin/console oauth:client:create "Onboarding App" https://app.example/callback --scopes=users,documents
#   client_id:     7f3c…   client_secret: a19e…   scopes: users documents
```

**Public** — a browser app (SPA: Vue/React/…) that *cannot* keep a secret. It
has no secret at all; **PKCE is mandatory** and it is restricted to the
`authorization_code` + `refresh_token` grants (never `client_credentials`). A
public client is marked internally by an empty `secret_hash`, which can never
match a real one.

```bash
php bin/console oauth:client:create:public "Vite SPA" http://localhost:5173/callback --scopes=users
#   client_id:     416b…   (no secret)
```

For a public client: `/authorize` rejects a request with no `code_challenge`
(`invalid_request`), and `/token` takes only `client_id` + `code_verifier` — no
`Authorization: Basic`, no `client_secret`. Make sure the SPA's dev/prod origin
is in `config` → `cors.allowed_origins`.

### Authorization-code flow (user-delegated)

```
1. GET /oauth/authorize?response_type=code&client_id=…&redirect_uri=…
        &state=…&code_challenge=…&code_challenge_method=S256
        [&scope=users%20documents]
   → if no session: 302 to /login?return_to=… (user logs in via SAML/LDAP,
     then is redirected back here)
   → 302 to <redirect_uri>?code=…&state=…

2. POST /oauth/token            (confidential: Authorization: Basic id:secret;
                                 public: client_id in the body, no secret)
     grant_type=authorization_code&code=…&redirect_uri=…&code_verifier=…
   → { "access_token", "token_type":"Bearer", "expires_in", "scope", "refresh_token" }
```

- `redirect_uri` must **exactly match** one registered for the client.
- **PKCE**: send `code_challenge` (S256) at authorize and the matching
  `code_verifier` at token; codes are single-use and short-lived.
- The resulting access token identifies the **user** (`type: user`).

```bash
# renew without bouncing the user through /authorize
curl -u <id>:<secret> -X POST http://localhost:8080/oauth/token \
     -d 'grant_type=refresh_token&refresh_token=<refresh>'
```

Refresh tokens are **rotated**: each use returns a new one and invalidates the
old. The new one keeps the **original expiry**, so a login lasts at most
`refresh_ttl` however often it's refreshed (BSI CON.10.A3), and the **original
scope**: a `scope` sent with a refresh is ignored, so a refresh never widens a login.

**Replay detection** (RFC 9700): all tokens descended from one login (one
authorization code) form a *family*. A spent refresh token or a spent code
presented again means it was copied, so the **whole family is revoked** and
logged as a security event (`OAuth token family revoked`). A front-end must
therefore never refresh twice in parallel; see
[Front-end Integration](frontend-integration.md#3-keep-the-tokens-memory--refresh).

### Ending a token (logout for API clients)

```bash
curl -u <id>:<secret> -X POST http://localhost:8080/oauth/revoke -d 'token=<access or refresh token>'
# → 200 {}   (also for unknown tokens, so nothing leaks)
```

A client can only revoke its own tokens. Public clients send `client_id` in the
body instead of Basic auth. Revoking any token of a login ends the whole
login (its family): access and refresh tokens. On logout, an app revokes its
refresh token and then sends the browser to `GET /login/logout` to end the
shared login session too.

Managing clients:

```bash
php bin/console oauth:client:list                     # id, public/secret, name, scopes, redirect URIs
php bin/console oauth:client:scopes <client_id> onboarding,documents  # replace the allowed scopes ("" = none)
php bin/console oauth:client:delete <client_id>        # e.g. an app is retired; revokes its tokens
```

### Client-credentials flow (service-to-service)

```bash
curl -u <id>:<secret> -X POST http://localhost:8080/oauth/token \
     -d 'grant_type=client_credentials&scope=users'
# → { "access_token", "token_type":"Bearer", "expires_in":900, "scope":"users" }   (no refresh)
curl -H 'Authorization: Bearer <token>' http://localhost:8080/users
```

The token identifies the **client** (`type: client`).

### Scopes: which modules an app may call

Each registered client (one per front-end app, one per calling service) has a
list of **allowed scopes**, and every code and token stores the scopes
**granted** to it. The convention is **scope = module name**: the URL segment
from `config/modules.php` (`users`, `documents`, `org`, …).

- **Asking**: `/oauth/authorize` and `grant_type=client_credentials` take an
  optional `scope` (space-delimited, `scope=users documents`). Without it the
  client gets **all** its allowed scopes. Asking for one it is not allowed is an
  error, `invalid_scope` (a redirect with `?error=invalid_scope` from
  `/authorize`, 400 from `/token`), never a silent cut.
- **Answer**: the token response always has `scope`, the granted list
  (`""` if none). `GET /login/whoami` shows it too, as `identity.scopes`.
- **Refresh** keeps the scope unchanged (see above).
- **Enforced** by the Kernel on every non-anonymous route: a token may call
  `/documents/…` only if it carries `documents`; otherwise **403**, logged as
  `Authorization denied: token lacks scope …`. Anonymous and platform routes (`/login`,
  `/oauth`, `/org`) need no scope. Routes can require more with
  `#[Authorize('scope', '…')]`; see [Authorization](authorization.md#scopes).
- **Changing** a client's scopes (`oauth:client:scopes`): a **removed** scope
  stops working for its tokens on the next request (the token's scopes are cut
  down to the client's current ones on every call). An **added** scope only
  reaches new logins; the users of that app get it at their next login.
- Tokens issued before migration `M0005_AddScopes` have no stored scope and
  are held to their client's allowed scopes, until they expire.

**Rolling out** (first deploy with M0005): existing clients have **no** allowed
scopes, so their tokens get 403 from every module. Before or right after
`migrate`, give each client its scopes:

```bash
php bin/console oauth:client:list
php bin/console oauth:client:scopes <client_id> onboarding,documents
```

`oauth2.require_module_scope => false` turns the module rule off as an
emergency switch; `config:check` reports it as an error.

### Errors, expiry & cleanup

- OAuth-style errors: `invalid_client` (401), `invalid_grant` (400),
  `invalid_scope` (400, or redirected from `/authorize`),
  `unsupported_grant_type` (400), `slow_down` (429 + `Retry-After`, after too
  many failures); `/authorize` redirects recoverable errors back to a valid
  `redirect_uri` with `?error=…&state=…`.
- Expiry is enforced on every validation — a token past `expires_at` never
  authenticates. Cleanup: the access-token table self-purges via an MSSQL
  trigger; run `php bin/console oauth:purge` (cron) to clear expired codes,
  refresh tokens and throttle counters too.

### Swapping in another OAuth provider

`TokenGuard` only calls `$this->tokens->validate($raw)`. To validate tokens with
external introspection or JWT instead, replace `TokenStore`/`TokenGuard` with one
that returns an `?Identity` — nothing else changes.

## Sessions

[`Session`](../src/Auth/Session.php) wraps PHP's native session in production and
is an in-memory array in tests (the `TestClient` uses the in-memory mode). Cookie
settings come from `config` → `session` (name, lifetime, `secure`, `http_only`,
`same_site`). It starts lazily, so only the login flow ever creates a session
cookie. API calls never do. The Kernel saves it at the end of the request; go
through `SessionGuard` rather than touching it directly.

The login session lets a user run several `/oauth/authorize` flows without
logging in again, until `session.idle_timeout` / `absolute_timeout`. There is
no "remember me" layer.

## Adding authentication requirements to routes

See [Authorization & Policies](authorization.md). In short:

```php
#[Authorize('authenticated')]                    // any signed-in identity
#[Authorize('authenticated', 'user', 'admin')]   // human with the admin role
#[Authorize('authenticated', 'client')]          // an inward service only
```
