<?php

declare(strict_types=1);

/**
 * Application configuration.
 *
 * This file is the committed, hardened baseline shared by everyone. Don't put
 * machine-specific values or secrets here, and don't edit it on a server.
 *
 * Each machine has a git-ignored `config/config.local.php` returning only the
 * keys it changes; it is deep-merged over the values below:
 *
 *   production / test servers   copy config/config.local.php.production-example
 *                               (database, IdP, origins, secrets)
 *   developer machines          copy config/config.local.php.example
 *                               (sqlite, fake LDAP, debug)
 *
 * Check a server's effective config with `php bin/console config:check`.
 */
$config = [
    // When true, 500 responses include the exception message. Never in
    // production (BSI CON.10.A10); enable it on developer machines only.
    'debug' => false,

    /**
     * The URL path the app is mounted under, stripped before routing. Leave ''
     * to auto-detect from the front controller's location (works for most
     * setups). Set it when the server can't be configured, e.g.
     *   '/foo/ws/public'            served under a sub-path, or
     *   '/foo/ws/public/index.php'  when URL rewriting is unavailable
     *                               (access routes as /foo/ws/public/index.php/users/5).
     */
    'base_path' => '',

    /**
     * CORS. Browsers send an OPTIONS preflight before cross-origin POSTs that
     * carry an Authorization header or a JSON body (e.g. POST /oauth/token).
     * The kernel answers that preflight and stamps these headers on responses.
     *
     * `allowed_origins` is an explicit allow-list of scheme://host[:port]
     * values, or ['*'] for any. With `allow_credentials => true` the matched
     * origin is echoed back (the spec forbids '*' together with credentials).
     * Leave `allowed_headers` null to mirror whatever the preflight requests.
     */
    'cors' => [
        'allowed_origins' => [], // e.g. ['https://app.example.com']
        'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'allowed_headers' => null, // null = reflect Access-Control-Request-Headers
        'allow_credentials' => false, // the API uses bearer tokens, not cookies
        'max_age' => 600,
    ],

    /**
     * Logging. Each channel writes its own daily-rotated file in `dir`, kept for
     * `max_files` days:
     *   application-YYYY-MM-DD.log   request lifecycle
     *   security-YYYY-MM-DD.log      logins, auth failures, policy denials
     *   error-YYYY-MM-DD.log         every ERROR, from any channel
     * `level` is the minimum PSR-3 level written. Set `path` to a stream (e.g.
     * 'php://stderr') to log to one stream instead of rotating files.
     */
    'logging' => [
        'dir' => dirname(__DIR__) . '/storage/logs',
        'level' => 'info', // 'debug' logs directory attributes (personal data)
        'max_files' => 14,
    ],

    /**
     * Database. The target is MSSQL (driver 'sqlsrv', needs ext-pdo_sqlsrv).
     * Use driver 'sqlite' with database ':memory:' or a file path for local
     * development, or provide an explicit 'dsn' for anything else.
     */
    'database' => [
        'driver' => 'sqlsrv',
        'host' => 'localhost',
        'port' => 1433,
        'database' => '',
        // A dedicated least-privilege login (read/write on this app's tables),
        // never 'sa' (BSI APP.3.1.A11).
        'username' => '',
        'password' => '',
        'encrypt' => true, // TLS to the database server
        // Only for a server whose certificate can't be validated (dev/self-
        // signed). Leaving it false makes the driver verify the certificate.
        'trust_server_certificate' => false,
    ],

    /**
     * Session storage (used by NativeSession in production).
     *
     * BSI CON.10.A3: sessions end on the server side after `idle_timeout`
     * seconds without a request and `absolute_timeout` seconds after login,
     * whatever the cookie says. The cookie is HTTPS-only, script-inaccessible
     * and SameSite.
     */
    'session' => [
        'name' => 'BAPERSBWSESSID',
        'lifetime' => 0,             // cookie lives until the browser closes
        'path' => '/',
        'secure' => true,            // only false for plain-HTTP local dev
        'http_only' => true,
        'same_site' => 'Lax',        // Lax so the SAML/OAuth redirects keep the session
        'idle_timeout' => 1800,      // 30 min
        'absolute_timeout' => 28800, // 8 h
    ],

    /**
     * Hardening.
     *
     * `throttle` limits failed authentications (BSI CON.10.A1/A6, APP.3.1.A1/A7):
     * per scope ('login' = /login/{provider}/callback, 'token' = /oauth/token
     * and /oauth/revoke)
     * and per key kind ('user' = account name, 'client' = OAuth client id,
     * 'ip' = client address). After `max_attempts` failures within `decay`
     * seconds the key is locked (429 + Retry-After) until the window ends.
     * Counters live in the auth_throttle table (run `php bin/console migrate`).
     *
     * `hsts_max_age` is sent as Strict-Transport-Security on HTTPS requests
     * (0 disables it).
     */
    'security' => [
        'hsts_max_age' => 31536000,
        'throttle' => [
            'limits' => [
                'login' => [
                    'user' => ['max_attempts' => 5, 'decay' => 900],
                    'ip' => ['max_attempts' => 20, 'decay' => 900],
                ],
                'token' => [
                    'client' => ['max_attempts' => 10, 'decay' => 300],
                    'ip' => ['max_attempts' => 30, 'decay' => 300],
                ],
            ],
        ],
    ],

    /**
     * Outward (human) authentication.
     *
     * `default` is the provider used by GET /login: SAML in production, where
     * the IdP also enforces MFA (BSI CON.10.A16). `enabled` gates which
     * providers may be used at all — list LDAP only if it is really needed as
     * a fallback.
     */
    'auth' => [
        'default' => 'saml',
        'enabled' => ['saml'],

        'ldap' => [
            // Development mode: authenticate against `users` from config, no
            // LDAP server. Developer machines only (config:check flags it).
            'fake' => false,
            'users' => [],

            // Real LDAP. The connection must be encrypted: ldaps:// or StartTLS
            // (plain ldap:// without StartTLS is refused).
            'host' => 'ldaps://ldap.example.com',
            'port' => 636,
            'start_tls' => false, // true for ldap:// on 389
            'timeout' => 5,
            // Service account for the DN lookup; leave empty for anonymous bind.
            'bind_dn' => '',
            'bind_password' => '',
            // Users are found by `user_attribute` under `base_dn` (Active
            // Directory: 'sAMAccountName'), then bound with their own password.
            'base_dn' => 'ou=people,dc=example,dc=com',
            'user_attribute' => 'uid',
            'attributes' => ['cn', 'mail', 'memberOf'],
        ],

        'saml' => [
            // Maps SAML attribute names onto the identity. Defaults cover the
            // common cases (displayName/cn, memberOf/groups) when omitted.
            'attribute_map' => [
                'display_name' => ['displayName', 'cn'],
                'roles' => ['memberOf', 'groups'],
            ],

            // Passed verbatim to the onelogin/php-saml toolkit. Fill in with
            // your SP and IdP details before enabling SAML in production.
            // Accept IdP-initiated responses (no AuthnRequest from this session).
            // Off: they can't be told apart from a planted login (login CSRF).
            'allow_unsolicited' => false,

            'settings' => [
                'strict' => true,
                'debug' => false,
                'security' => [
                    'wantAssertionsSigned' => true,
                    'rejectUnsolicitedResponsesWithInResponseTo' => true,
                    // Pin MFA at the IdP if it advertises a context class, e.g.
                    // 'requestedAuthnContext' => ['http://schemas.microsoft.com/claims/multipleauthn'],
                ],
                'sp' => [
                    'entityId' => 'https://service.example.com/login/saml/metadata',
                    'assertionConsumerService' => [
                        'url' => 'https://service.example.com/login/saml/callback',
                    ],
                ],
                'idp' => [
                    'entityId' => '',
                    'singleSignOnService' => ['url' => ''],
                    'x509cert' => '',
                ],
            ],
        ],
    ],

    /**
     * Which app modules this deployment serves (see src/ModuleMap.php).
     * null = all of config/modules.php: the central API for every front-end.
     * A list = only those, e.g. ['onboarding'] to run one front-end's API on
     * its own server. The platform modules (login, oauth, org) are always
     * mounted, and only the mounted modules' migrations run.
     */
    'modules' => [
        'enabled' => null,
    ],

    /**
     * Server-rendered HTML pages (src/Http/View.php), e.g. the LDAP login form.
     * Directories listed in `paths` are searched before resources/views, so a
     * deployment can restyle a page by copying resources/views/<name>/ there.
     */
    'views' => [
        'paths' => [],
    ],

    /**
     * Development only: Swagger UI at /openapi and the OpenAPI documents at
     * /openapi/<name> (e.g. /openapi/users), generated from the routes on each request (see
     * docs/openapi.md). "Authorize" signs in through /oauth/authorize with PKCE
     * as the public client in `client_id`; create it with
     *   php bin/console openapi:client http://127.0.0.1:8080
     * config:check reports `serve` as an error.
     */
    'openapi' => [
        'serve' => false,
        'client_id' => '',
    ],

    /**
     * Position-based roles (see src/Auth/OrgTreeRoleResolver.php).
     *
     * The IdP says who someone is and which posting they hold, as the identity
     * attribute `posting_attribute` (the SAML attribute name / lower-cased
     * LDAP attribute). Roles come from the org tree for that posting and are
     * re-read on every request.
     *
     * `source`: 'org_tree' — a user without a posting has no roles (fail
     * closed: the IdP cannot grant roles). 'provider' — such a user keeps the
     * IdP's roles (development only).
     *
     * `tables` overrides the table names (default dbo.org_tree,
     * dbo.role_assignments, dbo.roles on MSSQL; unqualified on sqlite).
     */
    'roles' => [
        'source' => 'org_tree',
        'posting_attribute' => 'posting_id',
        'tables' => [],
    ],

    /**
     * Inward (service-to-service) authentication: OAuth2 client-credentials.
     *
     * A client POSTs its id + secret to /oauth/token and receives a short-lived
     * bearer token (stored, hashed, in the oauth_tokens table). `ttl` is the
     * token lifetime in seconds — keep it short.
     *
     * Clients live in the oauth_clients table. Create one with:
     *   php bin/console oauth:client:create "My Service" https://app/callback --scopes=users
     *
     * Supports grant_type = client_credentials | authorization_code (with PKCE)
     * | refresh_token.
     */
    'oauth2' => [
        'ttl' => 900,            // access token lifetime (seconds)
        'code_ttl' => 300,       // authorization code lifetime (seconds)
        // Maximum lifetime of a user login via OAuth (seconds, 14 days): refresh
        // tokens rotate but keep this original expiry (BSI CON.10.A3).
        'refresh_ttl' => 1209600,
        // Scope = module name: a token reaches /documents/… only if its client
        // was granted the "documents" scope (oauth:client:create --scopes=…).
        // Leave on; switching it off lets every app call every module.
        'require_module_scope' => true,
    ],
];

/**
 * Deep-merge the machine's git-ignored overlay over the baseline above.
 * Associative arrays are merged key-by-key (recursively); any other value
 * (scalars and list arrays such as `allowed_origins`) replaces the baseline
 * wholesale. So a machine lists only what differs, without copying the file.
 */
$localConfig = __DIR__ . '/config.local.php';

// The test runner defines BAPERSBW_BASELINE_CONFIG so tests see the same
// config on every machine, whatever its config.local.php says.
if (is_file($localConfig) && !defined('BAPERSBW_BASELINE_CONFIG')) {
    $deepMerge = static function (array $base, array $over) use (&$deepMerge): array {
        foreach ($over as $key => $value) {
            if (
                is_string($key)
                && isset($base[$key])
                && is_array($base[$key])
                && is_array($value)
                && array_is_list($value) === false
            ) {
                $base[$key] = $deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    };

    $config = $deepMerge($config, (array) require $localConfig);
}

return $config;
