# Front-end Integration (React apps)

This service is the **one central API** behind all of the organisation's
front-ends. Each React app has **its own module**, a complete API for that app
(`/onboarding/…`), and is a separate **OAuth2 public client** whose scope is
that module. Sign-in, tokens and the user's roles come from the shared
**platform** (`/login`, `/oauth`, `/org`), the same for every app. This page is
everything a front-end developer needs.

An app's module can also be deployed **on its own** (platform + that module on
a separate server, see [Deployment → deployment models](deployment.md#deployment-models)).
The URLs are identical, so the app only changes `VITE_API_URL`.

```
 React app (app1.example.gov)              API (api.example.gov)                IdP (SAML)
 ─────────────────────────────            ─────────────────────               ──────────
 1. redirect ──────────────────────────►  GET /oauth/authorize
                                           no login session? ──► /login ─────► sign-in (+MFA)
                                           ◄──────────────── POST /login/saml/callback ◄─┘
 2. ◄─── redirect ?code=…&state=…  ◄────   code issued
 3. POST /oauth/token (code + PKCE) ────►  access + refresh token
 4. GET /orders  (Authorization: Bearer)►  roles from the org tree, policies, JSON
```

The login session at the API is shared by all apps: someone who signed in to
app 1 is signed in to app 2 without seeing the IdP again, until the session
times out (30 min idle, 8 h at most).

## 1. Register the app (once, by an API maintainer)

Each app, **and each environment of it**, gets its own public client (no
secret: a browser can't keep one; PKCE protects it instead), with the
**scope** of its module. A scope is a module name, the first path segment:
the onboarding app calls `/onboarding/…` and gets `onboarding`. Without its
scope, every call to a module answers **403**, however many roles the user
has. The platform (`/login`, `/oauth`, `/org/me`) needs no scope: every app
may sign in and read the user's roles.

```bash
php bin/console oauth:client:create:public "Onboarding (prod)" https://onboarding.example.gov/callback --scopes=onboarding
php bin/console oauth:client:create:public "Onboarding (dev)"  http://localhost:5173/callback --scopes=onboarding
php bin/console oauth:client:list
```

Normally an app needs exactly one scope, its own module: if it needs data that
lives in another module, that is a sign the data belongs in its own module (or
in the platform). Exceptions are possible
(`php bin/console oauth:client:scopes <client_id> onboarding,documents`); users
get the new scope at their next sign-in.

Then add the app's **origin** (`scheme://host[:port]`, no path) to
`cors.allowed_origins` in that server's `config/config.local.php`. The
`client_id` is not a secret; put it in the app's `.env`:

```
VITE_API_URL=https://api.example.gov
VITE_OAUTH_CLIENT_ID=3f9c…
VITE_OAUTH_REDIRECT_URI=https://onboarding.example.gov/callback
```

The redirect URI must match a registered one **exactly** (scheme, host, port,
path).

## 2. Sign in: authorization code + PKCE

Use a maintained library, e.g. [`oauth4webapi`](https://github.com/panva/oauth4webapi)
or `react-oidc-context` in plain OAuth2 mode, or the ~60 lines below. The API
implements standard OAuth2 (RFC 6749 + PKCE RFC 7636, S256 only).

```ts
// src/auth/oauth.ts
const API = import.meta.env.VITE_API_URL;
const CLIENT_ID = import.meta.env.VITE_OAUTH_CLIENT_ID;
const REDIRECT_URI = import.meta.env.VITE_OAUTH_REDIRECT_URI;

const b64url = (bytes: ArrayBuffer | Uint8Array) =>
  btoa(String.fromCharCode(...new Uint8Array(bytes))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const random = () => b64url(crypto.getRandomValues(new Uint8Array(32)));

/** Step 1: send the browser to the API's authorize endpoint. */
export async function login(returnTo = location.pathname) {
  const verifier = random();
  const state = random();
  const challenge = b64url(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier)));
  sessionStorage.setItem('oauth', JSON.stringify({ verifier, state, returnTo }));

  location.assign(`${API}/oauth/authorize?` + new URLSearchParams({
    response_type: 'code',
    client_id: CLIENT_ID,
    redirect_uri: REDIRECT_URI,
    state,
    code_challenge: challenge,
    code_challenge_method: 'S256',
    scope: 'onboarding',  // optional: omit to get all the client's scopes
  }));
}

/** Step 2+3: on /callback, exchange the code for tokens. */
export async function handleCallback(): Promise<string> {
  const params = new URLSearchParams(location.search);
  const saved = JSON.parse(sessionStorage.getItem('oauth') ?? '{}');
  sessionStorage.removeItem('oauth');
  if (params.get('error')) throw new Error(params.get('error_description') ?? params.get('error')!);
  if (!saved.state || params.get('state') !== saved.state) throw new Error('state mismatch');

  await tokenRequest({
    grant_type: 'authorization_code',
    code: params.get('code')!,
    redirect_uri: REDIRECT_URI,
    code_verifier: saved.verifier,
  });
  return saved.returnTo ?? '/';
}
```

`/oauth/token` takes a normal form post (`application/x-www-form-urlencoded`),
which is a CORS "simple request", so there is no preflight. The response:

```json
{ "access_token": "…", "token_type": "Bearer", "expires_in": 900, "scope": "onboarding", "refresh_token": "…" }
```

**The `scope` parameter.** A space-separated list of module names. Leave it out
and the token gets every scope the client was registered with; that is fine for
most apps. Send it to ask for less, if a client was registered with several. Asking for a scope the client was not registered with does not narrow
silently: the callback comes back with `?error=invalid_scope&state=…`, which
`handleCallback()` above throws. The `scope` in the token response is what was
granted; a refresh keeps it unchanged, so there's no point sending `scope` on
refresh.

## 3. Keep the tokens: memory + refresh

- **Access token**: in memory only (a module variable or React context). It
  lives 15 minutes.
- **Refresh token**: `sessionStorage` (survives a reload, gone when the tab
  closes), never `localStorage` or a cookie you set yourself.
- **Refresh tokens are single-use.** Each refresh returns a new pair. If an old
  refresh token is ever presented again, the API assumes it was stolen and
  **revokes the whole login** (RFC 9700). So never refresh twice in parallel:
  funnel every refresh through one promise, across tabs with the Web Locks API.
- A login lasts at most 14 days however often it is refreshed; after that, or
  after a revocation, the refresh fails and the user signs in again.

```ts
// src/auth/tokens.ts
let accessToken: string | null = null;
let expiresAt = 0;

export async function tokenRequest(body: Record<string, string>) {
  const res = await fetch(`${API}/oauth/token`, {
    method: 'POST',
    body: new URLSearchParams({ client_id: CLIENT_ID, ...body }),
  });
  if (!res.ok) {
    accessToken = null;
    sessionStorage.removeItem('refresh_token');
    throw new Error('token request failed: ' + res.status);
  }
  const t = await res.json();
  accessToken = t.access_token;
  expiresAt = Date.now() + (t.expires_in - 30) * 1000; // refresh 30 s early
  sessionStorage.setItem('refresh_token', t.refresh_token);
}

let refreshing: Promise<void> | null = null;

/** A valid access token, refreshing once (per browser, via a lock) if needed. */
export async function getAccessToken(): Promise<string | null> {
  if (accessToken && Date.now() < expiresAt) return accessToken;

  refreshing ??= navigator.locks.request('oauth-refresh', async () => {
    const refresh = sessionStorage.getItem('refresh_token'); // re-read inside the lock
    if (refresh) await tokenRequest({ grant_type: 'refresh_token', refresh_token: refresh });
  }).finally(() => { refreshing = null; });

  await refreshing.catch(() => {});
  return accessToken;
}
```

## 4. Call the API

```ts
// src/api/client.ts
export class ApiError extends Error {
  constructor(public status: number, public body: any) { super(body?.error ?? `HTTP ${status}`); }
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const token = await getAccessToken();
  if (!token) { await login(); throw new ApiError(401, null); }

  const res = await fetch(`${API}${path}`, {
    ...init,
    headers: { 'Content-Type': 'application/json', ...init.headers, Authorization: `Bearer ${token}` },
  });
  if (res.status === 204) return undefined as T;
  const body = await res.json().catch(() => null);
  if (res.status === 401) { await login(); }       // token revoked/expired beyond refresh
  if (!res.ok) throw new ApiError(res.status, body);
  return body as T;
}

// usage
const me = await api<User>('/users/me');
await api('/users', { method: 'POST', body: JSON.stringify({ username: 'carol' }) });
```

### Responses every app can rely on

| Status | Meaning | What the app does |
|---|---|---|
| `200`/`201` | JSON body: an object or a list, keys in `snake_case`, dates ISO 8601 | render |
| `204` | no body | done |
| `400` | malformed request (e.g. `/users/abc`) | bug in the app |
| `401` | no or invalid token (`WWW-Authenticate: Bearer`) | sign in again |
| `403` | signed in, but not allowed: the user lacks a role, or the app lacks the module's scope | show "no permission"; don't retry |
| `404` | not found (also used for things you may not know exist) | show not found |
| `422` | validation failed: `{"error", "status", "errors": {"field": "message"}}` | show messages next to fields |
| `429` | too many attempts, `Retry-After` header | wait |
| `5xx` | `{"error": "Internal Server Error"}`; details are only in the server log (with the `request_id`) | show a generic error |

Every error body has the shape `{"error": "…", "status": n}`.

### Lists: paging, sorting, search, filters

List endpoints such as `GET /users` are paged on the server. The request uses
`page`, `per_page`, `sort=-created_at,username`, `search=…` and
`filter[column]=value` / `filter[column][gte]=…`. The response is
`{"items": [...], "page", "per_page", "total", "total_pages"}`. Which columns
allow what is listed in the module's OpenAPI file. A table library in manual mode
(e.g. TanStack Table: `manualPagination`, `manualSorting`, `manualFiltering`)
maps its state onto these parameters. See [Data Tables](data-tables.md#the-request).

```ts
const page = await api<UserPage>('/users?' + new URLSearchParams({
  page: '2', per_page: '25', sort: '-created_at', search: 'anna', 'filter[email][contains]': '@example',
}));
```

## 5. Who is signed in, and what may they do

```ts
const me = await api<{ id: string; display_name: string; posting_id: string | null; roles: string[] }>('/org/me');
const canEdit = me.roles.includes('users.admin');
```

Roles come from the user's **posting in the org tree** and are re-read on every
request, so `/org/me` is always current. Use them to show or hide UI. **The API
enforces every rule itself**: hiding a button is convenience, not security.

`/org/me` and `GET /login/whoami` need no scope. `whoami` also lists the
token's `scopes`, i.e. which modules this app may call; handy when a 403 needs
explaining.

## 6. Sign out

```ts
export async function logout() {
  const refresh = sessionStorage.getItem('refresh_token');
  sessionStorage.removeItem('refresh_token');
  accessToken = null;
  if (refresh) {
    // ends this app's login (the access token too)
    await fetch(`${API}/oauth/revoke`, { method: 'POST', body: new URLSearchParams({ token: refresh, client_id: CLIENT_ID }) });
  }
  // ends the shared login session at the API, then comes back here
  location.assign(`${API}/login/logout?` + new URLSearchParams({
    client_id: CLIENT_ID,
    post_logout_redirect_uri: REDIRECT_URI,   // must be one of the client's registered redirect URIs
  }));
}
```

Two things stay signed in after this, by design:
- **other apps' tokens**: each app is its own login and logs out separately;
- **the IdP's own session**: the next sign-in may not ask for a password again.
  On shared workstations, also sign out at the IdP (ask the IAM team for its
  logout URL).

## Local development

- Run the API locally (`php -S 127.0.0.1:8080 -t public`, see
  [Getting Started](getting-started.md)); in dev, sign-in is the fake LDAP form
  (`devuser` / `secret`), not the IdP.
- Register a dev client with `http://localhost:5173/callback`; the dev config
  already allows the origin `http://localhost:5173`.
- Or point Vite's proxy at the API (`server.proxy: { '/api': 'http://127.0.0.1:8080' }`)
  to avoid CORS entirely while developing.

## Checklist for a new front-end

- [ ] one public client per app and environment; redirect URIs exact
- [ ] the client has the scope of the app's own module (and only exceptionally more)
- [ ] the app's origin is in `cors.allowed_origins` on each server
- [ ] PKCE S256 and `state` checked on the callback
- [ ] access token in memory, refresh token in `sessionStorage`, refresh behind one lock
- [ ] 401 → sign in, 403 → no permission, 422 → field errors
- [ ] logout revokes the refresh token and goes through `/login/logout`
- [ ] no authorization decision that exists only in the front-end
