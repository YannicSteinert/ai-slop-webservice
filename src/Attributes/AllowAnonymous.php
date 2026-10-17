<?php

declare(strict_types=1);

namespace bapersbw\Attributes;

use Attribute;

/**
 * Opts a route (or every route of a webservice class) out of the default
 * "authenticated" requirement.
 *
 * Routes are deny-by-default: a route without any #[Authorize] policy still
 * requires an authenticated identity (BSI CON.10.A2). Only routes that must be
 * reachable before login — the login flow itself, the OAuth endpoints — carry
 * this attribute, and they are expected to enforce their own checks.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class AllowAnonymous
{
}
