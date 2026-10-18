<?php

declare(strict_types=1);

namespace bapersbw\Policy;

/**
 * Implemented by a module's webservice to register the policies it owns, so a
 * module is self-contained: its routes, its data access, its migrations and
 * its authorization rules all live in its own folder, and nobody has to edit a
 * shared file (public/index.php) to add a policy.
 *
 * Policies are resolved lazily through the container on first use, so they may
 * declare constructor dependencies (a repository, the logger, …).
 *
 * Name policies "<module>.<rule>" (e.g. "products.owns"). Two modules claiming
 * the same name is a boot error rather than a silent override.
 *
 *   final class ProductsWebservice extends Webservice implements ProvidesPolicies
 *   {
 *       public static function policies(): array
 *       {
 *           return ['products.owns' => OwnsProductPolicy::class];
 *       }
 *   }
 */
interface ProvidesPolicies
{
    /** @return array<string, class-string<PolicyInterface>> policy name => policy class */
    public static function policies(): array;
}
