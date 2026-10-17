# Authorization & Policies

Authorization is **declarative and deny-by-default** (BSI CON.10.A2). The
Kernel asks the [`Gate`](../src/Policy/Gate.php) to evaluate each `#[Authorize]`
policy on a route before the handler runs. A denial becomes **401** when no one
is signed in, and **403 "Forbidden."** otherwise. The response doesn't name the
failed policy; the security log does.

```
#[Authorize('name')] on a route  ──►  Kernel  ──►  Gate::allows('name', request, args)  ──►  bool
                                                            │ false
                                                            ▼
                                              401 (anonymous) / 403 Forbidden
```

A route **without** any `#[Authorize]` still requires an authenticated identity:
the Kernel applies `authenticated` for you. To make a route public, opt out
explicitly with `#[AllowAnonymous]`, on the method or on the class. Only the
login flow and the OAuth endpoints do this, and they check the caller themselves:

```php
use bapersbw\Attributes\AllowAnonymous;

#[AllowAnonymous]
#[Route('GET', '/health')]
public function health(): Response { ... }
```

Roles are re-read on every request (from the org tree via the user's
`posting_id`), so a policy always sees the current roles, not the ones from login.

For objects addressed by id (`/orders/{id}`), checking the role isn't enough:
write a policy that checks the caller may access *that* object (see
`products.owns` below). BSI asks for access control on object references, too.

## The `#[Authorize]` attribute

[`#[Authorize]`](../src/Attributes/Authorize.php) names a policy and optional
arguments. It is repeatable and may sit on a **method** (that route) or the
**class** (every route in it); class + method policies are combined.

```php
use bapersbw\Attributes\Authorize;

#[Authorize('authenticated')]                 // policy name only
#[Authorize('authenticated', 'user', 'admin')] // name + arguments
#[Route('POST', '/')]
public function store(): Response { ... }
```

## Policies

A policy implements [`PolicyInterface`](../src/Policy/PolicyInterface.php):

```php
interface PolicyInterface
{
    /** @param list<string|int|float|bool> $arguments  the extra #[Authorize] args */
    public function authorize(Request $request, array $arguments): bool;
}
```

It reads whatever it needs from the request (the resolved `identity`, path
params, etc.) and returns `true` to allow. Example — only the owner may act:

```php
<?php

namespace bapersbw\Modules\Products\Policies;

use bapersbw\Auth\Identity;
use bapersbw\Http\Request;
use bapersbw\Policy\PolicyInterface;

final class OwnsProductPolicy implements PolicyInterface
{
    public function authorize(Request $request, array $arguments): bool
    {
        $identity = $request->attribute('identity');
        if (!$identity instanceof Identity) {
            return false;
        }

        $match = $request->attribute('route');          // the RouteMatch
        $ownerId = $match->parameters['owner_id'] ?? null;

        return $identity->id === $ownerId;
    }
}
```

## Registering a policy

Register it on the gate. The composition root exposes it via `$app->gate()`;
do this in [`public/index.php`](../public/index.php) (and in tests that need it):

```php
$app = new Application($config, $modules);
$app->gate()->register('products.owns', new OwnsProductPolicy());
```

Then guard the route:

```php
#[Authorize('products.owns')]
#[Route('PUT', '/{owner_id}/products/{id}')]
public function update(int $owner_id, int $id): Response { ... }
```

> A route that names a policy which was never registered fails closed:
> the gate throws `HttpException(500)` rather than silently allowing.

## The built-in `authenticated` policy

[`AuthenticatedPolicy`](../src/Policy/AuthenticatedPolicy.php) is registered for
you (as `authenticated`). It passes when there is an identity, optionally
constrained by type and/or roles given as arguments:

```php
#[Authorize('authenticated')]                    // any user or client
#[Authorize('authenticated', 'user')]            // humans only
#[Authorize('authenticated', 'client')]          // inward services only
#[Authorize('authenticated', 'user', 'admin')]   // human carrying the admin role
```

Arguments that equal `user`/`client` constrain the identity *type*; any other
argument is treated as a required *role*.

## Notes

- Policies run **after** identity resolution, so `request->attribute('identity')`
  is populated (or null) by the time a policy runs.
- A denied policy returns **401** for an anonymous caller and **403** for a
  signed-in one.
- The identity comes from the bearer token only; the login session cookie is
  never consulted, so there's nothing to forge cross-site (no CSRF tokens needed).
- Enforcement lives in the Kernel's `enforcePolicies()`; policy *logic* lives in
  your policy classes. Keep policies free of side effects — they answer a
  yes/no question.
