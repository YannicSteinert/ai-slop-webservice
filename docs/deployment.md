# Deployment Checklist

A practical checklist for putting the service on a server. The short version:

```bash
git clone … && cd webservice                       # or: git pull for an update
composer install --no-dev                          # optional: vendor/ is committed
cp config/config.local.php.production-example config/config.local.php   # first time only, then fill in
php bin/console migrate
php bin/console config:check                       # must say "OK — no errors."
```

The app boots without a database (the connection is lazy), but every
authenticated request needs it (tokens, roles).

## Deployment models

The code base holds the **platform** (Login, OAuth, Org: sign-in, tokens,
users' roles) and one **app module** per front-end. Each app module is a
complete API for its front-end and needs nothing but the platform, so the same
code can be deployed two ways, chosen per server with `modules.enabled` in
`config.local.php`:

| | Central API (default) | A module on its own |
|---|---|---|
| config | `'modules' => ['enabled' => null]` | `'modules' => ['enabled' => ['onboarding']]` |
| serves | the platform + every app module | the platform + that module |
| URLs | `/login`, `/oauth`, `/org`, `/onboarding/…`, `/documents/…` | `/login`, `/oauth`, `/org`, `/onboarding/…` |
| migrations | all modules' | the platform's + that module's |
| use it for | the normal case: all front-ends, one service | a front-end that must be isolated (own server, own network zone, own release cycle, separate data) |

The URLs are the same in both, so a front-end moves between them by changing
its API base URL. What a standalone instance has **of its own**:

- **its own database** (or schema): its own OAuth clients (register the app
  there), tokens and throttling. The org tables must exist there too, filled by
  the same HR/IAM sync, or roles are empty.
- **its own SAML service provider**: a separate `sp.entityId` / ACS URL, so
  register it at the IdP (`/login/saml/metadata`). Users still sign in at the
  same IdP, so single sign-on keeps working.
- its own login session: being signed in at the central API doesn't carry over;
  with IdP SSO users won't notice.

Pointing a standalone instance at the central database instead is possible
(shared clients and tokens), but then both must run the same code version, and
migrations must only run from one of them.

`modules.enabled` with a name that isn't in `config/modules.php` stops the app
at boot. The platform modules are always mounted, whether listed or not.

## 1. Server prerequisites

- [ ] **PHP 8.3+**.
- [ ] **`ext-pdo_sqlsrv`** loaded (plus Microsoft's ODBC driver at the OS level —
      the usual MSSQL-on-PHP requirement). Check: `php -m | grep sqlsrv`.
- [ ] Document root points at **`public/`**; route non-file requests to
      `public/index.php`. **Nothing outside `public/` may be reachable** (BSI
      CON.10.A7 / APP.3.1.A14): after deploying, check that
      `https://<you>/<mount>/composer.json`, `…/.git/HEAD`, `…/storage/logs/`
      and `…/config/config.php` return 403/404. If the server has to serve the
      project's parent folder (sub-path deployments like `/foo/ws/public/`),
      the root `web.config` (IIS) / `.htaccess` (Apache) block those paths.
      Keep them deployed.
- [ ] **HTTPS only**, TLS configured according to BSI TR-02102 (TLS 1.2+, no
      legacy ciphers); redirect HTTP → HTTPS at the server. The app sends
      HSTS on HTTPS requests. Behind a TLS-terminating proxy, have the proxy
      set `HTTPS=on` for PHP so the app sees the request as secure.
- [ ] Request size limit at the server (IIS `maxAllowedContentLength`,
      Apache `LimitRequestBody`).
- [ ] `tools/_debug.php` is **not** in `public/` (copy it there only while
      diagnosing, then delete the copy).
      - IIS: the included `public/web.config` handles it (install the **URL
        Rewrite** module).
      - Apache: the included `public/.htaccess` handles it.
      - nginx: `location / { try_files $uri /index.php$is_args$args; }`
- [ ] Mounted under a sub-path (e.g. `/foo/ws/public/`)? Usually automatic (base
      stripped from `SCRIPT_NAME`). If it resolves wrong, set config
      `base_path` (e.g. `'/foo/ws/public'`), or `BASE_PATH` env.
- [ ] **No URL Rewrite module / can't configure IIS?** Set
      `base_path => '/foo/ws/public/index.php'` and route through the script:
      `…/foo/ws/public/index.php/<module>/…` — no rewrite needed.
- [ ] **`storage/logs/`** exists and is writable by the web server user.

## 2. Configuration (`config/config.local.php`)

`config/config.php` is the committed, hardened baseline: **never edit it on a
server** (the next `git pull` would conflict, and secrets would end up in git).
Everything that is specific to a server, including all secrets, goes in
`config/config.local.php`, which is git-ignored and deep-merged over the
baseline. Start from the template:

```bash
cp config/config.local.php.production-example config/config.local.php
```

Restrict the file to the web server account (read) and administrators. Fill in:

- [ ] **`database`** → MSSQL `host`, `port`, `database`, `username`,
      `password` (a least-privilege login, never `sa`).
- [ ] **`cors.allowed_origins`** → every front-end's exact origin
      (`https://app.example.gov`). See [Front-end Integration](frontend-integration.md).
- [ ] **`auth.saml.settings`** → real `idp` (`entityId`, `singleSignOnService.url`,
      `x509cert`) and `sp` (`entityId`, `assertionConsumerService.url` =
      `https://<you>/login/saml/callback`). Give the IdP team the SP metadata at
      `https://<you>/login/saml/metadata`.
- [ ] **`roles.posting_attribute`** → the IdP attribute that carries the user's
      posting id (ask the IAM team). Make sure the org tables (`dbo.org_tree`,
      `dbo.roles`, `dbo.role_assignments`) are filled by the HR/IAM sync; without a
      posting a user has **no roles**.
- [ ] **`auth.ldap`** only if LDAP is enabled as a fallback → `host`, `base_dn`,
      `user_attribute` (AD: `sAMAccountName`), `bind_dn`/`bind_password`.
- [ ] **SAML needs HTTPS**: the AuthnRequest cookie is `SameSite=None; Secure`,
      which browsers only accept over HTTPS.

Then run `php bin/console config:check`. It reports development settings that
must not be live (debug, fake LDAP, sqlite, `roles.source = provider`, `'*'` or
plain-HTTP origins, an incomplete IdP, …), an unwritable log directory, an
unreachable database and pending migrations, and exits non-zero on any error,
so a deploy script can stop on it.

## 3. Hardened defaults — don't weaken them ⚠️

`config/config.php` ships the **production** values (BSI CON.10 / APP.3.1, see
[security.md](security.md)). A developer's `config.local.php` relaxes them; a
server's must not (`config:check` enforces the table below).

| Key | Baseline (production) | Why |
|---|---|---|
| `debug` | `false` | 5xx responses would otherwise reveal internals (A10) |
| `auth.ldap.fake` | `false`, no `users` | the dev account `devuser`/`secret` must not exist |
| `auth.default` / `enabled` | `saml` / `['saml']` | MFA at the IdP (A16). Add `ldap` only as a deliberate fallback |
| `auth.ldap.host` | `ldaps://…` | plain `ldap://` without `start_tls` is refused |
| `auth.saml.allow_unsolicited` | `false` | IdP-initiated responses look like login CSRF |
| `session.secure` | `true` | cookie only over HTTPS (A14) |
| `session.idle_timeout` / `absolute_timeout` | 1800 / 28800 s | session timeouts (A3). Adjust to your policy, but don't remove them |
| `security.throttle` | 5/20 per 15 min (login), 10/30 per 5 min (token) | failed-login limits (A1/A6) |
| `database.username` | your app login | least privilege, never `sa` (APP.3.1.A11) |
| `database.trust_server_certificate` | `false` | verify the DB server's TLS certificate |
| `logging.level` | `info` | `debug` logs directory attributes (personal data) |
| `cors.allowed_origins` | `[]` | add only your real front-end origin(s) |
| `roles.source` | `org_tree` | roles come only from the org tree; a user without a posting has none |
| `cors.allow_credentials` | `false` | the API uses bearer tokens, so cookies are never needed cross-origin |

## 4. Database setup

- [ ] Run migrations (creates the OAuth tables, `users`, `auth_throttle` for
      login lockout, and the org tables if they don't exist yet. Without it,
      login fails):
      ```bash
      php bin/console migrate
      php bin/console migrate:status   # verify all applied
      ```
- [ ] Register each front-end as a **public** client, one per app and
      environment, and each server-side caller as a confidential one (prints the
      secret once; store it):
      ```bash
      php bin/console oauth:client:create:public "Onboarding" https://onboarding.example.gov/callback
      php bin/console oauth:client:create "Nightly import job"
      php bin/console oauth:client:list
      ```
- [ ] Schedule cleanup of expired tokens and throttle counters (MSSQL also
      self-purges tokens via a trigger, but a cron is good hygiene):
      `php bin/console oauth:purge`.
- [ ] The DB login has only the rights it needs (read/write on the app's
      tables, plus `CREATE TABLE` only while migrating).

## 5. Smoke test after deploy

```bash
curl -i https://<you>/login                 # 200 (LDAP form) or 302 (SAML redirect)
curl -i https://<you>/users/1                # 401: routes are deny-by-default
curl -s https://<you>/login/saml/metadata | head -3   # SP metadata for the IdP
curl -sI https://<you>/login/whoami | grep -iE 'strict-transport|content-security|x-content-type'   # security headers present
# inward:
curl -X POST https://<you>/oauth/token \
     -d 'grant_type=client_credentials&client_id=<id>&client_secret=<secret>'   # 200 + access_token
curl -H 'Authorization: Bearer <token>' https://<you>/login/whoami              # 200 client identity
```

Check `storage/logs/` — each request logs an `info` line (with a `request_id`)
to `application-YYYY-MM-DD.log`, logins/auth failures go to
`security-YYYY-MM-DD.log`, and any `error` (with stack trace) also lands in
`error-YYYY-MM-DD.log`. Files rotate daily and keep `logging.max_files` days.

## 6. Operations (BSI process requirements)

These can't be done in code:

- [ ] **Penetration test / review** before go-live and regularly afterwards;
      results go to the ISB (APP.3.1.A22).
- [ ] **Patch management** (OPS.1.1.3): keep PHP and the libraries current;
      run `composer audit` regularly / in CI.
- [ ] **MFA** enforced at the SAML IdP (CON.10.A16).
- [ ] **Network**: only the app server may reach MSSQL and LDAP (APP.3.1.A11);
      consider a WAF for high protection needs (APP.3.1.A20).
- [ ] **Monitoring**: watch `security-*.log` for lockouts (`Login locked out`,
      `OAuth token endpoint locked`) and policy denials.

## Updating

```bash
git pull                         # config.local.php is git-ignored, so this never conflicts
php bin/console migrate
php bin/console config:check
```

Roll back code with `git checkout <previous tag>`; roll back a schema change
with `php bin/console migrate:rollback` **before** that, and only if the
migration's `down()` is safe for the data (the org tables' is a no-op on MSSQL).

## Notes

- **Sessions** end after `session.idle_timeout` without activity and at the
  latest `session.absolute_timeout` after login; there is no remember-me layer.
- **Several servers** behind a load balancer: the login session uses PHP's
  session storage, which is per server unless `session.save_handler` points at
  shared storage, or the balancer keeps a browser on one server. Tokens,
  throttling and roles are in the database and work on any server.
