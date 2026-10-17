<?php

declare(strict_types=1);

namespace bapersbw\Modules\Login;

use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Route;
use bapersbw\Auth\AuthManager;
use bapersbw\Auth\Identity;
use bapersbw\Auth\RateLimiter;
use bapersbw\Auth\SessionGuard;
use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Response;
use bapersbw\Logging\SecurityLogger;
use bapersbw\Modules\Users\UsersRepository;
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
 *   GET  /login/whoami                the bearer token's identity (401 if none)
 *   GET  /login/{provider}            begin login with a named provider
 *   GET|POST /login/{provider}/callback   complete login -> login session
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
final class LoginWebservice extends Webservice
{
    private const THROTTLE = 'login';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AuthManager $auth,
        private readonly SessionGuard $guard,
        private readonly UsersRepository $users,
        private readonly RateLimiter $limiter,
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
        $identity = $this->guard->user();
        $this->guard->logout();
        $this->logger->info('User logged out', ['subject' => $identity?->id]);

        return $this->ok(['logged_out' => true]);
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

    #[Route('GET', '/{provider}')]
    public function begin(string $provider): Response
    {
        return $this->auth->provider($provider)->initiate($this->request);
    }

    #[Route('GET', '/{provider}/callback')]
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

        // Roles come from the database (org tree), keyed by the user's posting.
        $postingId = $identity->attribute('posting_id');
        $roles = is_string($postingId) && $postingId !== '' ? $this->users->rolesForPosting($postingId) : [];
        $identity = $identity->withRoles($roles);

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

        return $returnTo !== null
            ? $this->redirect($returnTo)
            : $this->ok(['authenticated' => true, 'identity' => $identity]);
    }

    /**
     * A same-origin relative path to return to after login, or null. Only
     * relative paths are allowed, to prevent open-redirects.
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

        // Must be a single-slash absolute path on this host.
        if (!str_starts_with($candidate, '/') || str_starts_with($candidate, '//') || str_starts_with($candidate, '/\\')) {
            return null;
        }

        return $candidate;
    }
}
