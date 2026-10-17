<?php

declare(strict_types=1);

namespace bapersbw\Auth;

/**
 * Session store. In "native" mode it is backed by PHP's session (and sends the
 * cookie on {@see start()}); otherwise it is a plain in-memory array, which is
 * what the test client uses for isolation.
 *
 * It starts lazily on first use, so only the login flow ever creates a session
 * (and a cookie); API calls with a bearer token never do.
 */
final class Session
{
    /** @var array<string, mixed> */
    private array $data = [];

    private bool $started = false;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly bool $native = true,
        private readonly array $config = [],
    ) {
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }

        if ($this->native && session_status() !== PHP_SESSION_ACTIVE) {
            if (isset($this->config['name'])) {
                session_name((string) $this->config['name']);
            }
            session_set_cookie_params([
                'lifetime' => (int) ($this->config['lifetime'] ?? 0),
                'path' => (string) ($this->config['path'] ?? '/'),
                'secure' => (bool) ($this->config['secure'] ?? true),
                'httponly' => (bool) ($this->config['http_only'] ?? true),
                'samesite' => (string) ($this->config['same_site'] ?? 'Lax'),
            ]);
            // BSI CON.10.A3: use PHP's own session-id generation, refuse ids the
            // server never issued (fixation), cookies only (never ids in URLs),
            // and keep server-side data at least as long as the absolute timeout.
            session_start([
                'use_strict_mode' => true,
                'use_only_cookies' => true,
                'use_trans_sid' => false,
                'gc_maxlifetime' => max(1440, (int) ($this->config['absolute_timeout'] ?? 28800)),
            ]);
            $this->data = &$_SESSION;
        }

        $this->started = true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();

        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->start();
        unset($this->data[$key]);
    }

    /**
     * Rotate the session id, keeping data (defends against fixation). Starts
     * the session first: with lazy start, skipping this when the session isn't
     * open yet would keep a planted id alive across login.
     */
    public function regenerate(): void
    {
        $this->start();
        if ($this->native) {
            session_regenerate_id(true);
        }
    }

    /** Drop all session data and rotate the id (the old server-side data is deleted). */
    public function invalidate(): void
    {
        $this->start();
        $this->data = [];
        $this->regenerate();
    }

    public function save(): void
    {
        if ($this->native && $this->started) {
            session_write_close();
            $this->started = false;
        }
    }
}
