<?php

declare(strict_types=1);

namespace bapersbw\Policy;

use bapersbw\Auth\Identity;
use bapersbw\Http\Request;
use LogicException;

/**
 * Passes when the caller's token carries every scope named.
 *
 * A module's own scope (its URL segment) is already required by the Kernel on
 * every non-anonymous route; use this for anything beyond that, e.g. a route
 * in `reports` that also reads documents:
 *
 *   #[Authorize('scope', 'documents')]
 *   #[Authorize('scope', 'documents.write')]   a finer scope, if a module defines one
 *
 * Scopes limit the APP (the OAuth client); roles limit the USER. A route
 * usually needs both.
 */
final class ScopePolicy implements PolicyInterface
{
    public function authorize(Request $request, array $arguments): bool
    {
        if ($arguments === []) {
            throw new LogicException("#[Authorize('scope')] needs the scope to require.");
        }

        $identity = $request->attribute('identity');
        if (!$identity instanceof Identity) {
            return false;
        }

        foreach ($arguments as $scope) {
            if (!$identity->hasScope((string) $scope)) {
                return false;
            }
        }

        return true;
    }
}
