# Security & BSI IT-Grundschutz

How the service meets the BSI IT-Grundschutz-Kompendium (Edition 2023) modules
for web applications:

- **CON.10 Entwicklung von Webanwendungen**: what the code must do.
- **APP.3.1 Webanwendungen und Webservices**: what operations must configure.

Each requirement is listed with where it is implemented, or who has to do it if
it can't be done in code. "Ops" items are on the [deployment checklist](deployment.md).

Status: ✅ implemented · 🔧 ops / configuration · 📋 process (outside the code) · — not applicable

## CON.10: basic requirements (MUSS)

| Req. | Status | Implementation |
|---|---|---|
| **A1** Authentisierung | ✅ | One central component: [`AuthManager`](../src/Auth/AuthManager.php) plus the SAML/LDAP providers, built on established libraries (onelogin/php-saml, ext-ldap). **Failed-login limits:** [`RateLimiter`](../src/Auth/RateLimiter.php), configurable in `security.throttle.limits.login` (default: 5 per account and 20 per address per 15 min, then `429` + `Retry-After`). There is no client-side credential storage and no password reset (the IdP/directory owns passwords). The choice of method is documented [below](#choice-of-authentication-method). |
| **A2** Zugriffskontrolle | ✅ | Deny by default: a route without `#[Authorize]` still needs an authenticated identity ([`Kernel::enforcePolicies`](../src/Kernel.php)). Only routes marked `#[AllowAnonymous]` (the login flow, the OAuth endpoints) are public. An unregistered policy fails closed. Roles are **position-based**: read from the org tree for the posting the IdP names, on **every request**, so a withdrawn role or a move to another posting takes effect immediately; a user without a posting has no roles (fail closed, `roles.source = org_tree`). Policies see the matched route, so object-level checks are possible. Per-object checks (e.g. "may see user 5") belong in each module's policy; see [authorization.md](authorization.md). |
| **A3** Session-Management | ✅ | The API is stateless: each request carries a bearer token (random 256 bit, stored only as a SHA-256 hash, 15 min lifetime). The refresh token is single-use and rotates, but keeps its original expiry: a login lasts at most `oauth2.refresh_ttl` (14 days). Tokens can be ended explicitly with `POST /oauth/revoke` (RFC 7009), which ends the whole login (token family). A replayed refresh token or authorization code revokes its family (RFC 9700 reuse detection). The **login session** only carries the SAML/LDAP → `/oauth/authorize` handshake. It uses PHP's own session ids with `use_strict_mode` (no ids the server didn't issue), is cookie-only (no ids in URLs), and has a `Secure`/`HttpOnly`/`SameSite` cookie ([`Session`](../src/Auth/Session.php)). The id is renewed at login, also when the session was started lazily by that very request. Explicit logout (`POST /login/logout`, or `GET` for front-ends, which redirects only to a registered URI). Server-side **idle timeout** (30 min) and **absolute timeout** (8 h) ([`SessionGuard`](../src/Auth/SessionGuard.php)). Ending a session deletes all its data. |
| **A4** Kontrolliertes Einbinden / Weiterleitungen | ✅ | Redirect targets are limited to same-origin relative paths (`safeReturnTo`: no `//host`, backslashes or control characters, since browsers strip tabs and would turn `/<TAB>/evil` into `//evil`) or the client's **registered** `redirect_uri` (exact match). The app embeds no third-party content (CSP `default-src 'none'`). |
| **A5** Upload-Funktionen | — | There are no uploads. A module that adds one must restrict path, size and type (APP.3.1.A4). |
| **A6** Schutz vor automatisierter Nutzung | ✅ | Login, `/oauth/token` and `/oauth/revoke` are throttled per account/client **and** per address. Only *failures* count, so legitimate clients aren't slowed down. |
| **A7** Schutz vertraulicher Daten | ✅ 🔧 | Credentials only via POST. `Cache-Control: no-store` on every response. The password field is never echoed. Client secrets use `password_hash` (salted). Tokens, codes and throttle keys are stored only as SHA-256 hashes. Responses expose a minimal identity (no directory attributes). **Ops:** serve only `public/`; the root `.htaccess` / `web.config` are the safety net. |
| **A8** Eingabevalidierung / Ausgabekodierung | ✅ | Typed path parameters are validated (`/users/abc` → 400 or 404, never user 0). JSON output is encoded with `json_encode`, HTML (the login form) with `htmlspecialchars`. LDAP filters are built with `ldap_escape`. Body fields reach handlers raw; **each handler must validate its own inputs.** |
| **A9** SQL-Injection | ✅ | Prepared statements only ([`Connection`](../src/Database/Connection.php)). Column names can't be parameters, so [`Repository`](../src/Database/Repository.php) accepts only plain identifiers (`[A-Za-z_][A-Za-z0-9_]*`); table names come from code. |
| **A10** Restriktive Herausgabe von Informationen | ✅ 🔧 | 5xx responses are generic unless `debug` is on (`debug => false` is the baseline). Authorization failures don't name the policy. Login failures are generic ("Invalid credentials." / "Authentication failed."). Details go to the security log only. |

## CON.10: standard requirements (SOLLTE)

| Req. | Status | Implementation |
|---|---|---|
| **A11** Softwarearchitektur | ✅ | [architecture.md](architecture.md) and this page (security mechanisms, crypto). The external components needed to run it are listed [below](#external-components). |
| **A12** Verifikation essenzieller Änderungen | — | The app has no account-settings functions. A module that adds some should require re-authentication. |
| **A13** Fehlerbehandlung | ✅ | Every error is caught in the kernel, logged with a `request_id`, and the request is aborted. DB work can run in `Connection::transaction()` (rollback on error); each migration runs in its own transaction. An error in a policy denies access. |
| **A14** Sichere HTTP-Konfiguration | ✅ | Every response sets `Content-Security-Policy` (`default-src 'none'; frame-ancestors 'none'`), `X-Content-Type-Options: nosniff`, `Content-Type` with charset, `Cache-Control: no-store`, `X-Frame-Options: DENY` and `Referrer-Policy: no-referrer`. `Strict-Transport-Security` is sent on HTTPS. The cookie is `Secure; HttpOnly; SameSite=Lax`. |
| **A15** CSRF | ✅ | Prevented by design: the API authenticates **only** with a bearer token in the `Authorization` header, which a browser never attaches by itself. A forged cross-site request therefore arrives anonymous (`401`). The session cookie is never an API credential ([`Kernel::authenticate`](../src/Kernel.php)). CORS doesn't allow credentials. For the login itself, a SAML response must answer the AuthnRequest this browser started (InResponseTo, bound via a short-lived `HttpOnly` cookie), so a planted login is rejected. Residual risk: the LDAP form (off in the baseline) could be used for login CSRF, and logout can be triggered cross-site. Both are low impact, because neither grants API access. |
| **A16** Mehr-Faktor-Authentisierung | 🔧 | Delegated to the SAML IdP: require MFA there, and optionally pin it with `auth.saml.settings.security.requestedAuthnContext`. LDAP (password only) is therefore not enabled in the baseline. |

## CON.10: high protection needs (H)

| Req. | Status | Implementation |
|---|---|---|
| **A17** Blockade von Ressourcen | ✅ 🔧 | Throttling limits brute-force load. Logs rotate daily and keep `logging.max_files` days (default 14), so they can't fill the disk; control characters in log messages are escaped (no forged log lines). Request-size limits are set in the web server (`maxAllowedContentLength` / `LimitRequestBody`). |
| **A18** Kryptografische Absicherung | ✅ 🔧 | Tokens and secrets are hashed (SHA-256 / bcrypt). In transit: HTTPS (HSTS), TLS to MSSQL (`encrypt`, certificate verified), LDAPS/StartTLS (plain LDAP is refused). |

## APP.3.1 (operations)

| Req. | Status | Where |
|---|---|---|
| **A1** Authentisierung, Grenzwerte | ✅ | as CON.10.A1/A6 |
| **A4** Upload | — | |
| **A7** Automatisierte Nutzung | ✅ | as CON.10.A6 |
| **A14** Zugangsdaten / Quelltexte | ✅ 🔧 | Salted hashes. Document root = `public/`, plus the root `.htaccess`/`web.config` deny rules. |
| **A8** Systemarchitektur, **A9** Beschaffung | 📋 | Planning and procurement process |
| **A11** Hintergrundsysteme | ✅ 🔧 | DB over TLS with certificate validation and a least-privilege login (not `sa`). LDAP over TLS with an optional service account. Firewall: only the app server may reach the DB and LDAP. |
| **A12** Sichere Konfiguration | ✅ 🔧 | Routes declare their methods; anything else gets 405. Charset is UTF-8. No security details in responses. Config sits outside the web root. The diagnostics page is kept out of `public/` (`tools/_debug.php`). Limits on access attempts. |
| **A21** HTTP-Header / Cookies | ✅ | as CON.10.A14 |
| **A22** Penetrationstest und Revision | 📋 | Test before go-live and regularly afterwards, then hand the results to the ISB. |
| **A20** WAF (H) | 📋 🔧 | Operations decision |

Related modules outside the code: **OPS.1.1.3** patch management (`composer audit`,
PHP updates), **APP.3.2** web server (TLS according to TR-02102, request limits),
**CON.8** software development (code review, tests: `php tests/run.php`).

## Choice of authentication method

*(CON.10.A1 / APP.3.1.A1: "Der Auswahlprozess MUSS dokumentiert werden.")*

| Method | For | Reason |
|---|---|---|
| **SAML 2.0** via the organisation's IdP | People (production default) | Central identity, single sign-on, MFA and password policy enforced at the IdP, no passwords in this app. |
| **LDAP bind** | People (fallback only, off by default) | For environments without SSO. Password only (no MFA); requires TLS and is throttled. |
| **OAuth 2.0** client credentials | Services | Standard machine-to-machine auth with short-lived (15 min), revocable bearer tokens. Secrets are hashed. |
| **OAuth 2.0** authorization code + PKCE (S256) | SPAs / apps acting for a user | Standard delegated access. PKCE is required for public clients, "plain" is refused. Refresh tokens rotate on every use and can't outlive the login's maximum lifetime; tokens are revocable. |

## External components

Required to run the service, but not part of it:

- PHP 8.3+ with `pdo_sqlsrv` (plus the Microsoft ODBC driver), and optionally `ldap`
- IIS (URL Rewrite) or Apache, with TLS termination
- MSSQL (tables: `oauth_*`, `users`, `auth_throttle`, plus the org tree / role tables)
- SAML IdP; LDAP directory (optional)
- Libraries: onelogin/php-saml (with robrichards/xmlseclibs) and psr/log, pinned in
  `composer.lock`. Logging is built in ([`FileLogger`](../src/Logging/FileLogger.php)),
  keeping the dependency set (and its patching, OPS.1.1.3) small. `composer audit`
  reports no known vulnerabilities as of this release.

## Using the API from a browser app

Run the authorization-code flow with PKCE (S256) to get a token, then send it
on every call:

```js
await fetch('/users', { headers: { Authorization: `Bearer ${accessToken}` } });
```

No cookies and no CSRF token are involved.
