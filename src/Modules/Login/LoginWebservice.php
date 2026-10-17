<?php

declare(strict_types=1);

namespace bapersbw\Modules\Login;

use bapersbw\Auth\AuthManager;
use bapersbw\Auth\Identity;
use bapersbw\Auth\SessionGuard;
use bapersbw\Attributes\Route;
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
 *   GET  /login/logout                clear the session
 *   GET  /login/whoami                current identity (401 if none)
 *   GET  /login/{provider}            begin login with a named provider
 *   GET|POST /login/{provider}/callback   complete login -> session
 *
 * Literal routes are declared before "{provider}" so they win on match.
 */
final class LoginWebservice extends Webservice
{
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AuthManager $auth,
        private readonly SessionGuard $guard,
        private readonly UsersRepository $users,
        ?SecurityLogger $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    #[Route('GET', '/')]
    public function start(): Response
    {
        return $this->auth->default()->initiate($this->request);
    }

    #[Route('GET', '/logout')]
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
            throw new HttpException(401, 'Not signed in.');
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
        try {
            $identity = $this->auth->provider($provider)->complete($this->request);
        } catch (HttpException $e) {
            $this->logger->warning('Login failed via {provider}: {reason}', [
                'provider' => $provider,
                'reason' => $e->getMessage(),
            ]);
            throw $e;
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
        // logins get the identity as JSON. The session cookie keeps them logged
        // in for the session lifetime.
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
