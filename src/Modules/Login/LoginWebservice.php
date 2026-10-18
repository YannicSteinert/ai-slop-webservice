<?php

declare(strict_types=1);

namespace bapersbw\Modules\Login;

use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Route;
use bapersbw\Auth\AuthManager;
use bapersbw\Auth\Identity;
use bapersbw\Auth\RateLimiter;
use bapersbw\Auth\SamlLoginProvider;
use bapersbw\Auth\SessionGuard;
use bapersbw\Auth\TokenStore;
use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Response;
use bapersbw\Logging\SecurityLogger;
use bapersbw\PlatformModule;
use bapersbw\Webservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Outward authentication module, mounted under "login". Thin: provider
 * selection lives in {@see AuthManager} (config-driven), session handling in
 * {@see SessionGuard}, SAML/LDAP mechanics in the providers.
 *
 *   GET  /login                       begin login with the default provider
 *   POST /login/logout                end the login session
 *   GET  /login/logout                same, for a front-end navigating here; returns to
 *                                     ?post_logout_redirect_uri if registered for ?client_id
 *   GET  /login/whoami                the bearer token's identity (401 if none)
 *   GET  /login/saml/metadata         SAML SP metadata (to register this service at the IdP)
 *   GET  /login/{provider}            begin login with a named provider
 *   POST /login/{provider}/callback   complete login (LDAP form / SAML ACS) -> login session
 *
 * The login session only serves the handshake: OAuth /authorize sends the
 * browser here (return_to) and issues the code once it comes back logged in.
 * The API itself only accepts bearer tokens.
 *
 * Failed logins are throttled per account and per client address (BSI
 * CON.10.A1/A6); a locked caller gets 429 with Retry-After.
 *
 * Literal routes are declared before "{provider}" so they win on match.
 */
#[AllowAnonymous]
final class LoginWebservice extends Webservice implements PlatformModule
{
    private const THROTTLE = 'login';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AuthManager $auth,
        private readonly SessionGuard $guard,
        private readonly RateLimiter $limiter,
        private readonly TokenStore $tokens,
        ?SecurityLogger $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    #[Route('GET', '/')]
    public function start(): Response
    {
        return $this->auth->default()->initiate($this->request);
    }

    #[Route('POST', '/logout')]
    public function logout(): Response
    {
        $this->endLoginSession();

        return $this->ok(['logged_out' => true]);
    }

    /**
     * Browser logout for front-ends on another origin (like OIDC RP-initiated
     * logout): the app navigates here top-level, so the SameSite=Lax login
     * cookie is sent, and is redirected back to `post_logout_redirect_uri` if
     * that URI is registered for `client_id`. Unregistered targets get JSON,
     * never a redirect (no open redirect, BSI CON.10.A4).
     *
     * A GET because a cross-site POST would not carry the Lax cookie; the
     * worst a forged request can do is log someone out.
     */
    #[Route('GET', '/logout')]
    public function browserLogout(): Response
    {
        $this->endLoginSession();

        $clientId = (string) $this->request->query('client_id', '');
        $target = (string) $this->request->query('post_logout_redirect_uri', '');
        if ($clientId !== '' && $target !== '' && $this->tokens->redirectUriAllowed($clientId, $target)) {
            return $this->redirect($target);
        }

        return $this->ok(['logged_out' => true]);
    }

    private function endLoginSession(): void
    {
        $identity = $this->guard->user();
        $this->guard->logout();
        $this->logger->info('User logged out', ['subject' => $identity?->id]);
    }

    #[Route('GET', '/whoami')]
    public function whoami(): Response
    {
        $identity = $this->request->attribute('identity');
        if (!$identity instanceof Identity) {
            throw new HttpException(401, 'Not signed in.', ['WWW-Authenticate' => 'Bearer']);
        }

        return $this->ok(['identity' => $identity]);
    }

    /** SP metadata for registering this service at the IdP. */
    #[Route('GET', '/saml/metadata')]
    public function samlMetadata(): Response
    {
        $saml = $this->auth->provider('saml');
        if (!$saml instanceof SamlLoginProvider) {
            throw new HttpException(404, 'SAML is not enabled.');
        }

        return $saml->metadata();
    }

    #[Route('GET', '/{provider}')]
    public function begin(string $provider): Response
    {
        return $this->auth->provider($provider)->initiate($this->request);
    }

    #[Route('POST', '/{provider}/callback')]
    public function callback(string $provider): Response
    {
        $login = $this->auth->provider($provider);

        $keys = array_filter([
            'user' => (string) $login->subject($this->request),
            'ip' => $this->request->clientIp,
        ]);

        $retryAfter = $this->limiter->availableIn(self::THROTTLE, $keys);
        if ($retryAfter > 0) {
            $this->logger->warning('Login locked out via {provider}', [
                'provider' => $provider,
                'subject' => $keys['user'] ?? null,
                'ip' => $this->request->clientIp,
                'retry_after' => $retryAfter,
            ]);
            throw new HttpException(429, 'Too many failed login attempts. Try again later.', ['Retry-After' => (string) $retryAfter]);
        }

        try {
            $identity = $login->complete($this->request);
        } catch (HttpException $e) {
            $this->limiter->hit(self::THROTTLE, $keys);
            $this->logger->warning('Login failed via {provider}: {reason}', [
                'provider' => $provider,
                'reason' => $e->getMessage(),
                'ip' => $this->request->clientIp,
            ]);
            throw $e;
        }

        if (isset($keys['user'])) {
            $this->limiter->clear(self::THROTTLE, 'user', $keys['user']);
        }

        $this->guard->login($identity);
        $this->logger->info('Login succeeded via {provider}', [
            'provider' => $provider,
            'subject' => $identity->id,
            'type' => $identity->type,
        ]);

        // Browser flows (e.g. OAuth /authorize) send the user here with a
        // return_to and expect to be redirected back once logged in. Direct API
        // logins get the identity as JSON. The login session lasts until logout
        // or the session timeout; API access needs an OAuth token.
        $returnTo = $this->safeReturnTo();

        $response = $returnTo !== null
            ? $this->redirect($returnTo)
            : $this->ok(['authenticated' => true, 'identity' => $identity]);

        // The AuthnRequest it answered is spent.
        if ($login instanceof SamlLoginProvider) {
            $response->withHeader('Set-Cookie', $login->forgetRequestCookie($this->request));
        }

        return $response;
    }

    /**
     * A same-origin relative path to return to after login, or null (BSI
     * CON.10.A4: no open redirects). Besides "//host" and "/\host", control
     * characters are refused too: browsers strip tabs/newlines from URLs, so
     * "/<TAB>/evil.example" would turn into "//evil.example".
     */
    private function safeReturnTo(): ?string
    {
        $candidate = $this->request->input('return_to')
            ?? $this->request->input('RelayState')
            ?? $this->request->query('return_to')
            ?? $this->request->query('RelayState');

        if (!is_string($candidate) || $candidate === '') {
            return null;
        }

        // A single-slash absolute path on this host, without backslashes or
        // control characters anywhere.
        return preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1F\x7F]*$#D', $candidate) === 1 ? $candidate : null;
    }
}
