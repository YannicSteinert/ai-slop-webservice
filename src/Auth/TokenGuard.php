<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Http\Request;

/**
 * Resolves the caller's identity — a service or a user — from an OAuth2 bearer
 * token, validated against the {@see TokenStore} (the database). This is the
 * only API credential.
 *
 * It short-circuits when there is no bearer header, so anonymous requests
 * never touch the database.
 */
final class TokenGuard
{
    public function __construct(
        private readonly TokenStore $tokens,
    ) {
    }

    public function resolve(Request $request): ?Identity
    {
        $header = $request->header('authorization');
        if ($header === null || !preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return null;
        }

        return $this->tokens->validate(trim($m[1]));
    }
}
