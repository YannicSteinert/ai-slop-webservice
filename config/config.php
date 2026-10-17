<?php

declare(strict_types=1);

/**
 * Application configuration.
 *
 * This file is the committed baseline — edit it with your *production* values
 * (real MSSQL, SAML, real LDAP). For a machine that can't run those (local dev
 * with no MSSQL/LDAP/SSO), drop a `config/config.local.php` next to this file
 * returning only the keys you want to override; it is git-ignored and deep-
 * merged over the values below. See `config/config.local.php.example`.
 */
$config = [
    // When true, 500 responses include the exception message. Never in
    // production (BSI CON.10.A10); enable it in config.local.php only.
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
        'allowed_methods' => ['GET', 'POST', 'OPTIONS'],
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
            // LDAP server. Only ever enable it in config.local.php.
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
     * Inward (service-to-service) authentication: OAuth2 client-credentials.
     *
     * A client POSTs its id + secret to /oauth/token and receives a short-lived
     * bearer token (stored, hashed, in the oauth_tokens table). `ttl` is the
     * token lifetime in seconds — keep it short.
     *
     * Clients live in the oauth_clients table. Create one with:
     *   php bin/console oauth:client:create "My Service" https://app/callback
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
    ],
];

/**
 * Deep-merge an optional, git-ignored local overlay over the baseline above.
 * Associative arrays are merged key-by-key (recursively); any other value
 * (scalars and list arrays such as `allowed_origins` or the `users` map)
 * replaces the baseline wholesale. This lets a dev machine override only what
 * it needs (e.g. the database driver) without copying the whole file.
 */
$localConfig = __DIR__ . '/config.local.php';

if (is_file($localConfig)) {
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
