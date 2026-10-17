<?php

declare(strict_types=1);

namespace bapersbw\Auth;

/**
 * The login session: who completed SAML/LDAP login in this browser. It is not
 * an API credential — the kernel never reads it. Only the login handshake does:
 * /oauth/authorize uses it to issue a code for that user, who then calls the
 * API with the resulting bearer token.
 *
 * Sessions expire on the server side (BSI CON.10.A3), independent of the
 * cookie: after `idle_timeout` seconds without a request, and in any case
 * `absolute_timeout` seconds after login. An expired session is invalidated —
 * all its data is dropped and the id rotated — and the user has to log in again.
 */
final class SessionGuard
{
    private const KEY = '_auth_identity';

    private const LOGGED_IN_AT = '_auth_logged_in_at';

    private const LAST_ACTIVITY = '_auth_last_activity';

    public function __construct(
        private readonly Session $session,
        private readonly int $idleTimeout = 1800,
        private readonly int $absoluteTimeout = 28800,
    ) {
    }

    public function login(Identity $identity): void
    {
        // A fresh session id after authentication (defends against fixation).
        $this->session->regenerate();
        $this->session->set(self::KEY, $identity->toArray());
        $this->session->set(self::LOGGED_IN_AT, time());
        $this->session->set(self::LAST_ACTIVITY, time());
    }

    public function logout(): void
    {
        $this->session->invalidate();
    }

    public function user(): ?Identity
    {
        $data = $this->session->get(self::KEY);
        if (!is_array($data)) {
            return null;
        }

        $now = time();
        $loggedInAt = (int) $this->session->get(self::LOGGED_IN_AT, 0);
        $lastActivity = (int) $this->session->get(self::LAST_ACTIVITY, 0);

        if ($now - $lastActivity > $this->idleTimeout || $now - $loggedInAt > $this->absoluteTimeout) {
            $this->logout();

            return null;
        }

        $this->session->set(self::LAST_ACTIVITY, $now);

        return Identity::fromArray($data);
    }
}
