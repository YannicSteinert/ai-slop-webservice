<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Database\Connection;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OAuth2 server core (the resource server + token/authorize machinery).
 *
 * Supports three grants:
 *   - client_credentials  — a service authenticates itself (token = client).
 *   - authorization_code  — a client acts for a logged-in user (token = user),
 *                           with PKCE and refresh tokens.
 *   - refresh_token       — rotate a refresh token for a new access token.
 *
 * Lifetimes (BSI CON.10.A3): access tokens live `ttl` seconds; a refresh token
 * is single-use, and its successors inherit the original expiry, so a login
 * lasts at most `refresh_ttl` seconds however often it is refreshed. Tokens
 * can be ended explicitly with {@see revoke()} (POST /oauth/revoke).
 *
 * Replay detection (RFC 9700): all tokens from one login share a family. A
 * spent refresh token or authorization code presented again revokes the
 * family, so a stolen token is worth at most one use before everything dies.
 *
 * Scopes (RFC 6749 §3.3): each client has `allowed_scopes`; a code or token
 * carries the scopes granted to it, at most the allowed ones, and keeps them
 * across refresh. The Kernel requires the scope named after a module to call
 * it (see docs/authorization.md). Scope lists are space-delimited in the
 * database, as on the wire.
 *
 * All tokens/codes are stored only as SHA-256 hashes; `expires_at` is a unix
 * timestamp. Clients live in `oauth_clients`; the schema is owned by the OAuth
 * module. The HTTP endpoints (OAuthWebservice) are thin wrappers over this.
 */
final class TokenStore
{
    private const ACCESS = 'oauth_tokens';
    private const CLIENTS = 'oauth_clients';
    private const CODES = 'oauth_auth_codes';
    private const REFRESH = 'oauth_refresh_tokens';

    /** A scope is a module name ("documents"), optionally refined ("documents.read"). */
    private const SCOPE_PATTERN = '/^[a-z0-9][a-z0-9_.:-]{0,99}$/';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Connection $db,
        private readonly int $ttl = 900,          // access token lifetime
        private readonly int $codeTtl = 300,       // auth code lifetime
        private readonly int $refreshTtl = 1209600, // refresh token lifetime (14d)
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    // ---- Clients -----------------------------------------------------------

    /**
     * Register a client. Returns the credentials (secret shown once).
     *
     * @param list<string> $redirectUris allowed redirect URIs (for auth-code)
     * @param list<string> $scopes       scopes the client may be granted (module names)
     * @return array{client_id: string, client_secret: string}
     */
    public function createClient(string $name, array $redirectUris = [], array $scopes = []): array
    {
        $clientId = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));

        $this->db->execute(
            'INSERT INTO ' . self::CLIENTS . ' (client_id, name, secret_hash, redirect_uris, allowed_scopes) VALUES (?, ?, ?, ?, ?)',
            [$clientId, $name, password_hash($secret, PASSWORD_DEFAULT), json_encode(array_values($redirectUris)), $this->formatScopes($scopes)],
        );

        return ['client_id' => $clientId, 'client_secret' => $secret];
    }

    /**
     * Register a PUBLIC client — one with no secret, for use by browser apps
     * (SPAs) that cannot keep a secret. It is restricted to the PKCE-protected
     * authorization_code + refresh_token grants (never client_credentials).
     * Marked by an empty secret_hash, which can never match a real hash.
     *
     * @param list<string> $redirectUris
     * @param list<string> $scopes
     * @return array{client_id: string}
     */
    public function createPublicClient(string $name, array $redirectUris = [], array $scopes = []): array
    {
        $clientId = bin2hex(random_bytes(16));

        $this->db->execute(
            'INSERT INTO ' . self::CLIENTS . ' (client_id, name, secret_hash, redirect_uris, allowed_scopes) VALUES (?, ?, ?, ?, ?)',
            [$clientId, $name, '', json_encode(array_values($redirectUris)), $this->formatScopes($scopes)],
        );

        return ['client_id' => $clientId];
    }

    public function authenticateClient(string $clientId, string $secret): bool
    {
        $row = $this->db->selectOne(
            'SELECT secret_hash FROM ' . self::CLIENTS . ' WHERE client_id = ?',
            [$clientId],
        );

        // An empty stored hash marks a public client — it has no secret to verify.
        return $row !== null
            && (string) $row['secret_hash'] !== ''
            && password_verify($secret, (string) $row['secret_hash']);
    }

    /** A public client has no secret (PKCE-only). */
    public function isPublicClient(string $clientId): bool
    {
        $row = $this->db->selectOne(
            'SELECT secret_hash FROM ' . self::CLIENTS . ' WHERE client_id = ?',
            [$clientId],
        );

        return $row !== null && (string) $row['secret_hash'] === '';
    }

    public function clientExists(string $clientId): bool
    {
        return $this->db->selectOne('SELECT 1 AS x FROM ' . self::CLIENTS . ' WHERE client_id = ?', [$clientId]) !== null;
    }

    public function redirectUriAllowed(string $clientId, string $redirectUri): bool
    {
        $row = $this->db->selectOne('SELECT redirect_uris FROM ' . self::CLIENTS . ' WHERE client_id = ?', [$clientId]);
        if ($row === null) {
            return false;
        }

        $allowed = json_decode((string) ($row['redirect_uris'] ?? '[]'), true);

        return is_array($allowed) && in_array($redirectUri, $allowed, true);
    }

    /**
     * Replace the scopes a client may be granted. Takes effect on the next
     * request: tokens already issued lose any scope removed here (see
     * {@see validate()}). Returns false if the client is unknown.
     *
     * @param list<string> $scopes
     */
    public function setAllowedScopes(string $clientId, array $scopes): bool
    {
        if (!$this->clientExists($clientId)) {
            return false;
        }

        $this->db->execute(
            'UPDATE ' . self::CLIENTS . ' SET allowed_scopes = ? WHERE client_id = ?',
            [$this->formatScopes($scopes), $clientId],
        );

        return true;
    }

    /** @return list<string> */
    public function allowedScopes(string $clientId): array
    {
        $row = $this->db->selectOne('SELECT allowed_scopes FROM ' . self::CLIENTS . ' WHERE client_id = ?', [$clientId]);

        return $this->parseScopes($row['allowed_scopes'] ?? null) ?? [];
    }

    /**
     * The scopes to grant for a request's `scope` parameter: all the client's
     * allowed scopes when it asks for none, else exactly those asked for, or
     * null (→ invalid_scope) if it asks for one it is not allowed.
     *
     * @return list<string>|null
     */
    public function grantableScopes(string $clientId, ?string $requested): ?array
    {
        $allowed = $this->allowedScopes($clientId);
        $asked = preg_split('/\s+/', trim((string) $requested), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($asked === []) {
            return $allowed;
        }

        return array_diff($asked, $allowed) === [] ? array_values(array_unique($asked)) : null;
    }

    // ---- Authorization codes (authorize endpoint) --------------------------

    /**
     * Create a single-use authorization code and return the raw value.
     *
     * @param list<string>|null $scopes granted scopes; null = all the client's allowed scopes
     */
    public function createAuthCode(
        string $clientId,
        string $redirectUri,
        Identity $user,
        ?string $codeChallenge,
        ?string $codeChallengeMethod,
        ?array $scopes = null,
    ): string {
        $raw = bin2hex(random_bytes(32));

        $this->db->execute(
            'INSERT INTO ' . self::CODES . ' (code_hash, client_id, redirect_uri, principal, code_challenge, code_challenge_method, expires_at, scope)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $this->hash($raw),
                $clientId,
                $redirectUri,
                json_encode($user->toArray()),
                $codeChallenge,
                $codeChallenge !== null ? ($codeChallengeMethod ?: 'S256') : null,
                time() + $this->codeTtl,
                $this->formatScopes($this->checkGrant($clientId, $scopes)),
            ],
        );

        return $raw;
    }

    // ---- Token endpoint grants ---------------------------------------------

    /**
     * client_credentials: a token identifying the client itself (no refresh).
     *
     * @param list<string>|null $scopes granted scopes; null = all the client's allowed scopes
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string}
     */
    public function issueClientToken(string $clientId, ?array $scopes = null): array
    {
        $identity = new Identity(id: $clientId, type: Identity::TYPE_CLIENT, provider: 'oauth2');

        return $this->issueTokens($clientId, $identity, $this->checkGrant($clientId, $scopes), withRefresh: false);
    }

    /**
     * authorization_code: validate + consume the code (single use), verifying
     * the client, redirect_uri and PKCE, then issue user tokens.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}|null
     */
    public function redeemAuthCode(string $code, string $clientId, string $redirectUri, ?string $codeVerifier): ?array
    {
        $row = $this->db->selectOne(
            'SELECT client_id, redirect_uri, principal, code_challenge, code_challenge_method, expires_at, family_id, scope
             FROM ' . self::CODES . ' WHERE code_hash = ?',
            [$this->hash($code)],
        );
        if ($row === null) {
            return null;
        }

        // Consume immediately — a code is single-use even on a failed attempt.
        // Marking it (atomically) rather than deleting it lets a second use be
        // recognised: the code leaked, so everything issued from it is revoked.
        $family = bin2hex(random_bytes(16));
        $claimed = $this->db->execute(
            'UPDATE ' . self::CODES . ' SET used_at = ?, family_id = ? WHERE code_hash = ? AND used_at IS NULL',
            [time(), $family, $this->hash($code)],
        );
        if ($claimed !== 1) {
            $this->revokeFamily((string) ($this->db->selectOne(
                'SELECT family_id FROM ' . self::CODES . ' WHERE code_hash = ?',
                [$this->hash($code)],
            )['family_id'] ?? ''), 'authorization code replayed', (string) $row['client_id']);

            return null;
        }

        if ((int) $row['expires_at'] <= time()
            || !hash_equals((string) $row['client_id'], $clientId)
            || !hash_equals((string) $row['redirect_uri'], $redirectUri)
            || !$this->verifyPkce($row['code_challenge'], $row['code_challenge_method'], $codeVerifier)
        ) {
            return null;
        }

        $data = json_decode((string) $row['principal'], true);

        return is_array($data)
            ? $this->issueTokens($clientId, Identity::fromArray($data), $this->storedScopes($row['scope'], $clientId), withRefresh: true, family: $family)
            : null;
    }

    /**
     * refresh_token: rotate the refresh token (single use) for a fresh pair.
     * The new tokens carry the scopes of the login they continue, unchanged.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}|null
     */
    public function refresh(string $refreshToken, string $clientId): ?array
    {
        $row = $this->db->selectOne(
            'SELECT client_id, principal, expires_at, family_id, scope FROM ' . self::REFRESH . ' WHERE token_hash = ?',
            [$this->hash($refreshToken)],
        );
        if ($row === null) {
            return null;
        }

        // Rotate: the presented refresh token is now spent. It is marked, not
        // deleted, and claimed atomically: if it was already spent, it has been
        // used twice — by the app and by someone who stole it — so the whole
        // family is revoked and the user has to log in again (RFC 9700 §4.14).
        $claimed = $this->db->execute(
            'UPDATE ' . self::REFRESH . ' SET used_at = ? WHERE token_hash = ? AND used_at IS NULL',
            [time(), $this->hash($refreshToken)],
        );
        if ($claimed !== 1) {
            $this->revokeFamily((string) ($row['family_id'] ?? ''), 'refresh token reused', (string) $row['client_id']);

            return null;
        }

        if ((int) $row['expires_at'] <= time() || !hash_equals((string) $row['client_id'], $clientId)) {
            return null;
        }

        $data = json_decode((string) $row['principal'], true);

        // The new refresh token keeps the old expiry: refreshing never extends
        // the login beyond its maximum lifetime.
        return is_array($data)
            ? $this->issueTokens(
                $clientId,
                Identity::fromArray($data),
                $this->storedScopes($row['scope'], $clientId),
                withRefresh: true,
                refreshExpiresAt: (int) $row['expires_at'],
                family: ($row['family_id'] ?? null) !== null ? (string) $row['family_id'] : null,
            )
            : null;
    }

    /**
     * End a token (access or refresh) issued to $clientId (RFC 7009), together
     * with every token of its family — logging out ends the login, not just
     * the one token presented. Unknown or foreign tokens are ignored, so the
     * caller learns nothing about them.
     */
    public function revoke(string $rawToken, string $clientId): void
    {
        $hash = $this->hash($rawToken);
        foreach ([self::ACCESS, self::REFRESH] as $table) {
            $row = $this->db->selectOne(
                'SELECT family_id FROM ' . $table . ' WHERE token_hash = ? AND client_id = ?',
                [$hash, $clientId],
            );
            if ($row === null) {
                continue;
            }

            $this->db->execute('DELETE FROM ' . $table . ' WHERE token_hash = ?', [$hash]);
            if (($row['family_id'] ?? null) !== null) {
                $this->revokeFamily((string) $row['family_id']);
            }
        }
    }

    /**
     * Delete every access and refresh token of a family. With a $reason the
     * event is logged as a security incident (a replayed code/refresh token).
     */
    private function revokeFamily(string $family, ?string $reason = null, ?string $clientId = null): void
    {
        if ($family === '') {
            return;
        }

        $removed = $this->db->execute('DELETE FROM ' . self::ACCESS . ' WHERE family_id = ?', [$family])
            + $this->db->execute('DELETE FROM ' . self::REFRESH . ' WHERE family_id = ? AND used_at IS NULL', [$family]);

        if ($reason !== null) {
            $this->logger->warning('OAuth token family revoked: {reason}', [
                'reason' => $reason,
                'client' => $clientId,
                'tokens_revoked' => $removed,
            ]);
        }
    }

    /** Remove a client and every token and code issued to it. Returns false if unknown. */
    public function deleteClient(string $clientId): bool
    {
        foreach ([self::ACCESS, self::REFRESH, self::CODES] as $table) {
            $this->db->execute('DELETE FROM ' . $table . ' WHERE client_id = ?', [$clientId]);
        }

        return $this->db->execute('DELETE FROM ' . self::CLIENTS . ' WHERE client_id = ?', [$clientId]) === 1;
    }

    /** @return list<array{client_id: string, name: string, public: bool, redirect_uris: list<string>, scopes: list<string>}> */
    public function listClients(): array
    {
        return array_map(fn (array $row) => [
            'client_id' => (string) $row['client_id'],
            'name' => (string) $row['name'],
            'public' => (string) $row['secret_hash'] === '',
            'redirect_uris' => (array) (json_decode((string) $row['redirect_uris'], true) ?: []),
            'scopes' => $this->parseScopes($row['allowed_scopes']) ?? [],
        ], $this->db->select('SELECT client_id, name, secret_hash, redirect_uris, allowed_scopes FROM ' . self::CLIENTS . ' ORDER BY name'));
    }

    // ---- Resource server ---------------------------------------------------

    /**
     * Resolve a raw access token to its identity (user or client), or null.
     *
     * The identity carries the token's scopes, cut down to what its client is
     * allowed now: removing a scope from a client takes effect on the next
     * request, like a withdrawn role. (A token from before scopes existed has
     * none stored and gets the client's allowed scopes.)
     */
    public function validate(string $rawToken): ?Identity
    {
        $row = $this->db->selectOne(
            'SELECT t.principal, t.scope, c.allowed_scopes FROM ' . self::ACCESS . ' t
             JOIN ' . self::CLIENTS . ' c ON c.client_id = t.client_id
             WHERE t.token_hash = ? AND t.expires_at > ?',
            [$this->hash($rawToken), time()],
        );
        if ($row === null) {
            return null;
        }

        $data = json_decode((string) $row['principal'], true);
        if (!is_array($data)) {
            return null;
        }

        $allowed = $this->parseScopes($row['allowed_scopes']) ?? [];
        $granted = $this->parseScopes($row['scope']) ?? $allowed;

        return Identity::fromArray($data)->withScopes(array_values(array_intersect($granted, $allowed)));
    }

    // ---- Housekeeping ------------------------------------------------------

    /** Delete expired access tokens, auth codes and refresh tokens. */
    public function purgeExpired(): int
    {
        $now = time();

        return $this->db->execute('DELETE FROM ' . self::ACCESS . ' WHERE expires_at < ?', [$now])
            + $this->db->execute('DELETE FROM ' . self::CODES . ' WHERE expires_at < ?', [$now])
            + $this->db->execute('DELETE FROM ' . self::REFRESH . ' WHERE expires_at < ?', [$now]);
    }

    // ---- Internals ---------------------------------------------------------

    /**
     * @param list<string> $scopes
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token?: string}
     */
    private function issueTokens(
        string $clientId,
        Identity $identity,
        array $scopes,
        bool $withRefresh,
        ?int $refreshExpiresAt = null,
        ?string $family = null,
    ): array {
        // User logins form a family (see revokeFamily); client tokens don't.
        if ($withRefresh) {
            $family ??= bin2hex(random_bytes(16));
        }

        $scope = $this->formatScopes($scopes);
        $access = bin2hex(random_bytes(32));
        $this->db->execute(
            'INSERT INTO ' . self::ACCESS . ' (token_hash, client_id, principal, expires_at, family_id, scope) VALUES (?, ?, ?, ?, ?, ?)',
            [$this->hash($access), $clientId, json_encode($identity->toArray()), time() + $this->ttl, $family, $scope],
        );

        $result = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $this->ttl, 'scope' => $scope];

        if ($withRefresh) {
            $refresh = bin2hex(random_bytes(32));
            $this->db->execute(
                'INSERT INTO ' . self::REFRESH . ' (token_hash, client_id, principal, expires_at, family_id, scope) VALUES (?, ?, ?, ?, ?, ?)',
                [$this->hash($refresh), $clientId, json_encode($identity->toArray()), $refreshExpiresAt ?? time() + $this->refreshTtl, $family, $scope],
            );
            $result['refresh_token'] = $refresh;
        }

        return $result;
    }

    private function verifyPkce(?string $challenge, ?string $method, ?string $verifier): bool
    {
        if ($challenge === null || $challenge === '') {
            return true; // no PKCE was requested at authorize time
        }
        if ($verifier === null || $verifier === '') {
            return false;
        }

        // Only S256 is accepted; "plain" would let anyone who saw the
        // authorize URL redeem the code.
        if ($method !== 'S256') {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    /**
     * The scopes to issue: the client's allowed ones for null, else $scopes,
     * which must be among them (the endpoints check first, via grantableScopes()).
     *
     * @param list<string>|null $scopes
     * @return list<string>
     */
    private function checkGrant(string $clientId, ?array $scopes): array
    {
        $allowed = $this->allowedScopes($clientId);
        if ($scopes === null) {
            return $allowed;
        }

        $extra = array_diff($scopes, $allowed);
        if ($extra !== []) {
            throw new LogicException("Client [$clientId] is not allowed scope(s): " . implode(' ', $extra));
        }

        return array_values(array_unique($scopes));
    }

    /**
     * Scopes stored on a code or refresh token. One from before scopes existed
     * (NULL) gets the client's allowed scopes.
     *
     * @return list<string>
     */
    private function storedScopes(mixed $stored, string $clientId): array
    {
        return $this->parseScopes($stored) ?? $this->allowedScopes($clientId);
    }

    /**
     * Parse a stored, space-delimited scope list; null for NULL (not set).
     *
     * @return list<string>|null
     */
    private function parseScopes(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        return preg_split('/\s+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @param list<string> $scopes */
    private function formatScopes(array $scopes): string
    {
        foreach ($scopes as $scope) {
            if (!is_string($scope) || preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
                throw new InvalidArgumentException(
                    'Invalid scope [' . (is_string($scope) ? $scope : gettype($scope)) . ']: use lowercase module names such as "documents".',
                );
            }
        }

        return implode(' ', array_values(array_unique($scopes)));
    }

    private function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }
}
