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
 *   initiate() -> redirect to the IdP with an AuthnRequest, and remember its ID
 *                 in a short-lived cookie
 *   complete() -> process the SAMLResponse posted back to the ACS endpoint; it
 *                 must answer that AuthnRequest (InResponseTo), so a response
 *                 the browser didn't ask for — IdP-initiated, or planted by a
 *                 third party to log the user into *their* account — is rejected
 *
 * The request ID travels in its own cookie rather than the session because the
 * IdP posts the response cross-site: a SameSite=Lax session cookie isn't sent
 * with that POST, a SameSite=None one is (HTTPS only, as browsers require).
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
    public const REQUEST_COOKIE = 'bapersbw_saml_request';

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
        $returnTo = $request->query('return_to');
        $auth = $this->auth();
        $url = $auth->login(is_string($returnTo) ? $returnTo : null, [], false, false, true);

        $cookie = sprintf(
            '%s=%s; Path=/; Max-Age=600; HttpOnly; %s',
            self::REQUEST_COOKIE,
            rawurlencode((string) $auth->getLastRequestID()),
            $request->secure ? 'Secure; SameSite=None' : 'SameSite=Lax',
        );

        return Response::redirect($url)->withHeader('Set-Cookie', $cookie);
    }

    /**
     * This service provider's SAML metadata (entity id, ACS URL, certificate),
     * for registering the service at the IdP. Public by nature.
     */
    public function metadata(): Response
    {
        $settings = $this->auth()->getSettings();
        $xml = $settings->getSPMetadata();
        $errors = $settings->validateMetadata($xml);
        if ($errors !== []) {
            throw new HttpException(500, 'SAML SP metadata is invalid: ' . implode(', ', $errors));
        }

        return new Response($xml, 200, ['Content-Type' => 'application/samlmetadata+xml; charset=utf-8']);
    }

    /** Expire the AuthnRequest cookie once a response has been processed. */
    public function forgetRequestCookie(Request $request): string
    {
        return sprintf(
            '%s=; Path=/; Max-Age=0; HttpOnly; %s',
            self::REQUEST_COOKIE,
            $request->secure ? 'Secure; SameSite=None' : 'SameSite=Lax',
        );
    }

    /** Credentials are checked (and throttled) at the IdP. */
    public function subject(Request $request): ?string
    {
        return null;
    }

    public function complete(Request $request): Identity
    {
        $auth = $this->auth();

        $requestId = $request->cookie(self::REQUEST_COOKIE);
        $allowUnsolicited = (bool) ($this->config['allow_unsolicited'] ?? false);
        if (($requestId === null || $requestId === '') && !$allowUnsolicited) {
            $this->logger->warning('SAML response rejected: no AuthnRequest pending for this browser');
            throw new HttpException(401, 'Authentication failed.');
        }

        try {
            $auth->processResponse($requestId !== '' ? $requestId : null);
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
        $map = (array) ($this->config['attribute_map'] ?? []);

        $roles = [];
        foreach ((array) ($map['roles'] ?? ['memberOf', 'groups']) as $key) {
            if (isset($attributes[$key])) {
                $roles = array_values(array_map('strval', (array) $attributes[$key]));
                break;
            }
        }

        return new Identity(
            id: (string) $auth->getNameId(),
            type: Identity::TYPE_USER,
            displayName: $this->first($attributes, (array) ($map['display_name'] ?? ['displayName', 'cn'])) ?? (string) $auth->getNameId(),
            roles: $roles,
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
     * The first value of the first of $keys present in $attributes.
     *
     * @param array<string, mixed> $attributes
     * @param array<int, string>   $keys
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
