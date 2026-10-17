<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Request;
use bapersbw\Http\Response;
use OneLogin\Saml2\Auth as SamlAuth;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Redirect-based SAML login (the production outward path), backed directly by
 * onelogin/php-saml.
 *
 *   initiate() -> redirect to the IdP with an AuthnRequest, remembering its ID
 *                 in the session
 *   complete() -> process the SAMLResponse posted back to the ACS endpoint; it
 *                 must answer that AuthnRequest (InResponseTo), so a response
 *                 the user's browser didn't ask for — IdP-initiated or planted
 *                 by a third party (login CSRF) — is rejected
 *
 * The onelogin settings array is passed straight through from config
 * (auth.saml.settings); the toolkit reads the SAMLResponse from the request
 * superglobals, as it is designed to. Failure reasons are logged, not returned.
 *
 * MFA (BSI CON.10.A16) is the IdP's job: require it there, and optionally pin
 * it with settings.security.requestedAuthnContext.
 *
 * @see config/config.php → auth.saml
 */
final class SamlLoginProvider implements LoginProviderInterface
{
    private const REQUEST_ID = '_saml_request_id';

    private readonly LoggerInterface $logger;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly ?Session $session = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function initiate(Request $request): Response
    {
        $returnTo = $request->query('return_to');
        $auth = $this->auth();
        $url = $auth->login(is_string($returnTo) ? $returnTo : null, [], false, false, true);

        $this->session?->set(self::REQUEST_ID, $auth->getLastRequestID());

        return Response::redirect($url);
    }

    /** Credentials are checked (and throttled) at the IdP. */
    public function subject(Request $request): ?string
    {
        return null;
    }

    public function complete(Request $request): Identity
    {
        $auth = $this->auth();

        $requestId = $this->session?->get(self::REQUEST_ID);
        $this->session?->remove(self::REQUEST_ID);

        $allowUnsolicited = (bool) ($this->config['allow_unsolicited'] ?? false);
        if (!is_string($requestId) && !$allowUnsolicited) {
            $this->logger->warning('SAML response rejected: no AuthnRequest pending in this session');
            throw new HttpException(401, 'Authentication failed.');
        }

        try {
            $auth->processResponse(is_string($requestId) ? $requestId : null);
        } catch (Throwable $e) {
            $this->logger->warning('SAML response could not be processed: {reason}', ['reason' => $e->getMessage()]);
            throw new HttpException(401, 'Authentication failed.');
        }

        if ($auth->getErrors() !== [] || !$auth->isAuthenticated()) {
            $this->logger->warning('SAML authentication failed: {reason}', [
                'reason' => (string) $auth->getLastErrorReason(),
                'errors' => $auth->getErrors(),
            ]);
            throw new HttpException(401, 'Authentication failed.');
        }

        $attributes = $auth->getAttributes();

        return new Identity(
            id: (string) $auth->getNameId(),
            type: Identity::TYPE_USER,
            displayName: $this->first($attributes, ['displayName', 'cn']) ?? (string) $auth->getNameId(),
            roles: array_values((array) ($attributes['memberOf'] ?? $attributes['groups'] ?? [])),
            attributes: $attributes,
            provider: 'saml',
        );
    }

    private function auth(): SamlAuth
    {
        try {
            return new SamlAuth((array) ($this->config['settings'] ?? []));
        } catch (Throwable $e) {
            // The kernel only shows 5xx details in debug mode.
            throw new HttpException(500, 'SAML is not correctly configured: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $attributes
     * @param list<string>         $keys
     */
    private function first(array $attributes, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($attributes[$key])) {
                $value = $attributes[$key];

                return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
            }
        }

        return null;
    }
}
