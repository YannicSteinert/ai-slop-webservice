# Deployment Checklist

A practical checklist for putting the service into production. It is **not**
"just edit config" — there are a few operational steps and dev defaults to flip.

`vendor/` is committed, so `composer install` is optional. The app boots without
a database (the connection is lazy); only DB-backed routes (OAuth) need it.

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

## 2. Configuration (`config/config.php`)

> `config/config.php` is the production file — edit it directly here. The local
> dev overlay (`config/config.local.php`) is git-ignored, so a fresh clone won't
> have one; if you ever copied it onto the server, delete it (it would override
> these values, e.g. forcing sqlite).


- [ ] **`database`** → your MSSQL `host`, `port`, `database`, `username`,
      `password` (`encrypt` on for Azure SQL / enforced TLS).
- [ ] **`auth.saml.settings`** → real `idp` (`entityId`, `singleSignOnService.url`,
      `x509cert`) and `sp` (`entityId`, `assertionConsumerService.url` pointing at
      `https://<you>/login/saml/callback`).
- [ ] **`auth.ldap`** (only if LDAP is enabled) → real `host`, `base_dn`,
      `user_attribute` (AD: `sAMAccountName`), and `bind_dn`/`bind_password` if
      the directory doesn't allow anonymous search.
- [ ] **SAML behind HTTPS**: the AuthnRequest cookie is `SameSite=None; Secure`,
      which browsers only accept over HTTPS. Without HTTPS, SAML login can't
      complete.

## 3. Hardened defaults — don't weaken them ⚠️

`config/config.php` ships the **production** values (BSI CON.10 / APP.3.1, see
[security.md](security.md)). Development relaxes them in the git-ignored
`config.local.php`, which must never reach the server.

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
| `cors.allow_credentials` | `false` | the API uses bearer tokens, so cookies are never needed cross-origin |

## 4. Database setup

- [ ] Run migrations (creates `oauth_tokens`, `oauth_clients`, `users`, and
      `auth_throttle` for login lockout. Without it, login fails):
      ```bash
      php bin/console migrate
      php bin/console migrate:status   # verify all applied
      ```
- [ ] Register each inward OAuth client (prints the secret once — store it):
      ```bash
      php bin/console oauth:client:create "Onboarding App"
      ```
- [ ] Schedule cleanup of expired tokens and throttle counters (MSSQL also
      self-purges tokens via a trigger, but a cron is good hygiene):
      `php bin/console oauth:purge`.
- [ ] The DB login has only the rights it needs (read/write on the app's
      tables, plus `CREATE TABLE` only while migrating).

## 5. Smoke test after deploy

```bash
curl -i https://<you>/login                 # 200 (LDAP form) or 302 (SAML redirect)
curl -i https://<you>/users/1/show           # 401: routes are deny-by-default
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

## Notes

- **Secrets** currently live in `config/config.php` as plaintext. For a hardened
  deploy, read them from environment variables / a secret store instead of
  committing real values. (Ask if you want the env-var config variant.)
- **`UsersWebservice`** returns hard-coded demo data — it is the example module,
  not wired to the `users` table. Replace it with real logic (and inject
  `UsersRepository`) before relying on it.
- **Sessions** end after `session.idle_timeout` without activity and at the
  latest `session.absolute_timeout` after login; there is no remember-me layer.
