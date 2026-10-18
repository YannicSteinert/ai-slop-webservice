<?php

declare(strict_types=1);

namespace bapersbw\Policy;

use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Request;
use Closure;
use LogicException;

/**
 * Registry and entry point for policies. Register a policy by name, then guard
 * routes with #[Authorize('name')]; the kernel enforces them via {@see allows()}.
 *
 * A policy is registered either as an instance or as a factory closure that
 * builds it on first use (how module policies from {@see ProvidesPolicies} are
 * wired, so they can be autowired without being built on every request).
 */
final class Gate
{
    /** @var array<string, PolicyInterface|Closure(): PolicyInterface> */
    private array $policies = [];

    /** @param PolicyInterface|Closure(): PolicyInterface $policy */
    public function register(string $name, PolicyInterface|Closure $policy): void
    {
        $this->policies[$name] = $policy;
    }

    /**
     * Register a policy that must not already exist: two modules claiming the
     * same name is a configuration error, not something to resolve silently.
     *
     * @param PolicyInterface|Closure(): PolicyInterface $policy
     */
    public function add(string $name, PolicyInterface|Closure $policy): void
    {
        if ($this->has($name)) {
            throw new LogicException("Policy [$name] is already registered.");
        }

        $this->register($name, $policy);
    }

    public function has(string $name): bool
    {
        return isset($this->policies[$name]);
    }

    /** @param list<string|int|float|bool> $arguments */
    public function allows(string $name, Request $request, array $arguments = []): bool
    {
        if (!isset($this->policies[$name])) {
            // Fail closed: a route asked for a policy that was never registered.
            throw new HttpException(500, "No policy registered for [$name].");
        }

        $policy = $this->policies[$name];
        if ($policy instanceof Closure) {
            $policy = $this->policies[$name] = $policy();
        }

        return $policy->authorize($request, $arguments);
    }
}
