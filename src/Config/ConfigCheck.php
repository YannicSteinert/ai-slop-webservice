<?php

declare(strict_types=1);

namespace bapersbw\Config;

/**
 * Production readiness check of the effective config (baseline + the
 * machine's config.local.php): `php bin/console config:check`. Run it after
 * every deploy; it exits non-zero when anything is an error.
 *
 * Errors are development settings or holes that must not be live; warnings
 * are worth a second look but may be deliberate.
 */
final class ConfigCheck
{
    /**
     * @param array<string, mixed> $config
     * @return list<array{level: 'error'|'warning', message: string}>
     */
    public static function run(array $config): array
    {
        $issues = [];
        $error = static function (string $message) use (&$issues): void {
            $issues[] = ['level' => 'error', 'message' => $message];
        };
        $warning = static function (string $message) use (&$issues): void {
            $issues[] = ['level' => 'warning', 'message' => $message];
        };

        $auth = (array) ($config['auth'] ?? []);
        $enabled = array_map('strtolower', (array) ($auth['enabled'] ?? []));
        $cors = (array) ($config['cors'] ?? []);
        $db = (array) ($config['database'] ?? []);

        if ($config['debug'] ?? false) {
            $error('debug is on: 500 responses reveal internals (BSI CON.10.A10).');
        }
        if (!($config['session']['secure'] ?? true)) {
            $error('session.secure is off: the login cookie would travel over plain HTTP.');
        }
        if (($config['roles']['source'] ?? 'org_tree') !== 'org_tree') {
            $error("roles.source is not 'org_tree': users without a posting keep the IdP's roles.");
        }

        if (!($config['oauth2']['require_module_scope'] ?? true)) {
            $error('oauth2.require_module_scope is off: every registered app can call every module.');
        }

        if ($config['openapi']['serve'] ?? false) {
            $error('openapi.serve is on: Swagger UI and the full API description are public at /openapi.');
        }

        if (in_array('ldap', $enabled, true) && ($auth['ldap']['fake'] ?? false)) {
            $error('auth.ldap.fake is on: the configured dev users can log in.');
        }
        if (in_array('ldap', $enabled, true)) {
            $warning('LDAP login is enabled: it has no MFA. Prefer SAML only (BSI CON.10.A16).');
        }
        if (in_array('saml', $enabled, true)) {
            $saml = (array) ($auth['saml']['settings'] ?? []);
            if (($saml['idp']['entityId'] ?? '') === '' || ($saml['idp']['x509cert'] ?? '') === '') {
                $error('auth.saml.settings.idp is incomplete (entityId / x509cert).');
            }
            if (str_contains((string) ($saml['sp']['entityId'] ?? ''), 'example.com')) {
                $error('auth.saml.settings.sp still points at service.example.com.');
            }
            if (!($saml['strict'] ?? true)) {
                $error('auth.saml.settings.strict is off: SAML responses are not fully validated.');
            }
            if ($auth['saml']['allow_unsolicited'] ?? false) {
                $error('auth.saml.allow_unsolicited is on: IdP-initiated responses enable login CSRF.');
            }
        }

        $origins = (array) ($cors['allowed_origins'] ?? []);
        if (in_array('*', $origins, true)) {
            $error("cors.allowed_origins contains '*': list each front-end origin.");
        }
        if ($origins === []) {
            $warning('cors.allowed_origins is empty: no browser front-end on another origin can call the API.');
        }
        foreach ($origins as $origin) {
            $host = (string) parse_url((string) $origin, PHP_URL_HOST);
            if (str_starts_with((string) $origin, 'http://') && !in_array($host, ['localhost', '127.0.0.1'], true)) {
                $error("cors origin {$origin} is plain HTTP.");
            }
            if (in_array($host, ['localhost', '127.0.0.1'], true)) {
                $warning("cors origin {$origin} is a local development origin.");
            }
        }
        if ($cors['allow_credentials'] ?? false) {
            $warning('cors.allow_credentials is on: the API uses bearer tokens and does not need cookies cross-origin.');
        }

        if (($db['driver'] ?? '') === 'sqlite') {
            $error('database.driver is sqlite: a development database.');
        } else {
            if (strtolower((string) ($db['username'] ?? '')) === 'sa') {
                $error("database.username is 'sa': use a least-privilege login (BSI APP.3.1.A11).");
            }
            if (!($db['encrypt'] ?? true)) {
                $error('database.encrypt is off: database traffic is unencrypted.');
            }
            if ($db['trust_server_certificate'] ?? false) {
                $warning("database.trust_server_certificate is on: the server's certificate is not verified.");
            }
        }

        if (($config['logging']['level'] ?? 'info') === 'debug') {
            $warning('logging.level is debug: directory attributes (personal data) are logged.');
        }
        if ((int) ($config['security']['hsts_max_age'] ?? 31536000) <= 0) {
            $warning('security.hsts_max_age is 0: no HSTS.');
        }

        return $issues;
    }
}
