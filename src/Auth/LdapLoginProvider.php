<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Request;
use bapersbw\Http\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Credential-based login (the dev/fallback outward path).
 *
 * In `fake` mode it authenticates against users defined in config — no LDAP
 * server or ext-ldap needed. Otherwise it binds against a real directory via
 * ext-ldap. initiate() renders a minimal form; API clients may POST credentials
 * straight to the callback.
 *
 * @see config/config.php → auth.ldap
 */
final class LdapLoginProvider implements LoginProviderInterface
{
    private readonly LoggerInterface $logger;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function initiate(Request $request): Response
    {
        $returnTo = htmlspecialchars((string) $request->query('return_to', ''), ENT_QUOTES);
        $action = htmlspecialchars($request->url('/login/ldap/callback'), ENT_QUOTES);
        $html = <<<HTML
            <!doctype html><html lang="en"><head><meta charset="utf-8"><title>Sign in</title></head>
            <body><form method="post" action="{$action}" autocomplete="off">
              <input type="hidden" name="return_to" value="{$returnTo}">
              <label>Username <input name="username" autocomplete="username" autofocus></label><br>
              <label>Password <input name="password" type="password" autocomplete="current-password"></label><br>
              <button type="submit">Sign in</button>
            </form></body></html>
            HTML;

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            // No scripts or styles at all; the form may only post back to us.
            'Content-Security-Policy' => "default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }

    public function subject(Request $request): ?string
    {
        $username = trim((string) $request->input('username', ''));

        return $username === '' ? null : $username;
    }

    public function complete(Request $request): Identity
    {
        $username = trim((string) $request->input('username', ''));
        $password = (string) $request->input('password', '');

        if ($username === '' || $password === '') {
            throw new HttpException(401, 'Username and password are required.');
        }

        $attributes = ($this->config['fake'] ?? false)
            ? $this->authenticateFake($username, $password)
            : $this->authenticateLdap($username, $password);

        if ($attributes === null) {
            throw new HttpException(401, 'Invalid credentials.');
        }

        return new Identity(
            id: $username,
            type: Identity::TYPE_USER,
            displayName: $attributes['display_name'] ?? $username,
            roles: $attributes['roles'] ?? [],
            attributes: $attributes['attributes'] ?? [],
            provider: 'ldap',
        );
    }

    /** @return array<string, mixed>|null */
    private function authenticateFake(string $username, string $password): ?array
    {
        $user = $this->config['users'][$username] ?? null;
        if ($user === null) {
            $this->logger->warning('LDAP (fake mode) auth failed: user {user} is not in the configured users list', ['user' => $username]);

            return null;
        }

        $stored = (string) ($user['password'] ?? '');
        $valid = str_starts_with($stored, '$')
            ? password_verify($password, $stored)
            : hash_equals($stored, $password);

        if (!$valid) {
            $this->logger->warning('LDAP (fake mode) auth failed: password mismatch for {user}', ['user' => $username]);

            return null;
        }

        return [
            'display_name' => $user['display_name'] ?? $username,
            'roles' => $user['roles'] ?? [],
            'attributes' => $user['attributes'] ?? [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function authenticateLdap(string $username, string $password): ?array
    {
        if (!extension_loaded('ldap')) {
            throw new HttpException(500, 'ext-ldap is not installed; use auth.ldap.fake = true for development.');
        }
        if ($password === '') {
            return null; // avoid accidental anonymous bind
        }

        $host = (string) ($this->config['host'] ?? '');
        $startTls = (bool) ($this->config['start_tls'] ?? true);

        // Passwords must never cross the network in clear (BSI APP.3.1.A11):
        // require ldaps:// or StartTLS.
        if (!str_starts_with(strtolower($host), 'ldaps://') && !$startTls) {
            $this->logger->error('LDAP refused: {host} is neither ldaps:// nor StartTLS', ['host' => $host]);
            throw new HttpException(500, 'LDAP connection is not encrypted (use ldaps:// or start_tls).');
        }

        $connection = @ldap_connect($host, (int) ($this->config['port'] ?? 389));
        if ($connection === false) {
            throw new HttpException(500, 'Unable to connect to the LDAP server (check host/port).');
        }
        ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, (int) ($this->config['timeout'] ?? 5));

        if ($startTls && !str_starts_with(strtolower($host), 'ldaps://')) {
            if (!@ldap_start_tls($connection)) {
                $this->logger->warning('LDAP StartTLS failed: {error}', ['error' => ldap_error($connection)]);
                throw new HttpException(500, 'LDAP StartTLS negotiation failed.');
            }
        }

        // Step 1: bind for the DN lookup — as the configured service account,
        // or anonymously if none is set — then search by uid to discover the
        // user's real DN. We cannot construct it from a template because the
        // entries are indexed by uid but their DN is keyed on another attribute (cn).
        $bindDn = $this->config['bind_dn'] ?? null;
        $bound = is_string($bindDn) && $bindDn !== ''
            ? @ldap_bind($connection, $bindDn, (string) ($this->config['bind_password'] ?? ''))
            : @ldap_bind($connection);
        if (!$bound) {
            $this->logger->warning('LDAP lookup bind failed: {error}', [
                'error' => ldap_error($connection),
            ]);

            return null;
        }

        $dn = $this->resolveUserDn($connection, $username);
        if ($dn === null) {
            $this->logger->warning('LDAP: no entry found for uid {user}', ['user' => $username]);

            return null;
        }

        // Step 2: bind as that DN with the supplied password to verify it.
        if (!@ldap_bind($connection, $dn, $password)) {
            // The real reason (bad credentials, server down, TLS, …)
            // — generic to the client, specific in the log.
            ldap_get_option($connection, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diagnostic);
            $this->logger->warning('LDAP bind failed for {dn}: {error} {diagnostic}', [
                'dn' => $dn,
                'error' => ldap_error($connection),
                'diagnostic' => (string) $diagnostic,
            ]);

            return null;
        }

        return array_merge([
            'display_name' => $username,
            'roles' => [],
            'attributes' => ['dn' => $dn],
        ], $this->fetchAttributes($connection, $dn));
    }

    /**
     * Search the directory for the user's entry and return its real DN. The
     * user is looked up by `user_attribute` (default uid; sAMAccountName for
     * Active Directory) under `base_dn`.
     *
     * @param \LDAP\Connection $connection
     */
    private function resolveUserDn(mixed $connection, string $username): ?string
    {
        $baseDn = (string) ($this->config['base_dn'] ?? '');
        if ($baseDn === '') {
            $this->logger->error('LDAP: auth.ldap.base_dn is required for DN lookup.');

            return null;
        }

        $attribute = (string) ($this->config['user_attribute'] ?? 'uid');
        $filter = '(' . $attribute . '=' . ldap_escape($username, '', LDAP_ESCAPE_FILTER) . ')';
        $search = @ldap_search($connection, $baseDn, $filter, ['dn']);
        if ($search === false) {
            $this->logger->warning('LDAP search failed: {error}', ['error' => ldap_error($connection)]);

            return null;
        }

        $entries = ldap_get_entries($connection, $search);

        return isset($entries[0]['dn']) ? (string) $entries[0]['dn'] : null;
    }

    /**
     * Read the configured `attributes` from the user's own entry (bound as the
     * user): cn → display_name, memberOf → roles. Binary values (e.g.
     * objectGUID) are base64-encoded so the identity stays valid JSON.
     *
     * @param \LDAP\Connection $connection
     * @return array<string, mixed>
     */
    private function fetchAttributes(mixed $connection, string $dn): array
    {
        $wanted = (array) ($this->config['attributes'] ?? []);
        $search = $wanted === [] ? false : @ldap_read($connection, $dn, '(objectClass=*)', $wanted);
        $entry = $search === false ? [] : (ldap_get_entries($connection, $search)[0] ?? []);

        $attrs = [];
        foreach ($entry as $key => $value) {
            if (!is_string($key) || $key === 'count' || $key === 'dn') {
                continue;
            }
            $values = is_array($value) ? array_values(array_diff_key($value, ['count' => 0])) : [$value];
            $attrs[strtolower($key)] = array_map(
                static fn (mixed $v): string => preg_match('//u', (string) $v) === 1 ? (string) $v : 'base64:' . base64_encode((string) $v),
                $values,
            );
        }

        $result = ['attributes' => ['dn' => $dn] + $attrs];
        if (isset($attrs['cn'][0])) {
            $result['display_name'] = $attrs['cn'][0];
        }
        if (isset($attrs['memberof'])) {
            $result['roles'] = $attrs['memberof'];
        }

        return $result;
    }
}
