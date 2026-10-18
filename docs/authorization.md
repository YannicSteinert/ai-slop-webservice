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

Roles are re-read on every request from the **org tree** (see
[Position-based roles](#position-based-roles) below), so a policy always sees
the current roles, not the ones from login.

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

        $match = $request->attribute('route');          // the RouteMatch (handler + path parameters)
        $ownerId = $match->parameters['owner_id'] ?? null; // raw strings, before casting

        return $identity->id === $ownerId;
    }
}
```

## Registering a policy

The module that owns a policy registers it: its webservice implements
[`ProvidesPolicies`](../src/Policy/ProvidesPolicies.php). No shared file is
edited, and tests boot with the module's policies automatically.

```php
use bapersbw\Policy\ProvidesPolicies;

final class ProductsWebservice extends Webservice implements ProvidesPolicies
{
    public static function policies(): array
    {
        return ['products.owns' => OwnsProductPolicy::class];
    }
}
```

The policy is built through the container the first time it is needed, so its
constructor may ask for a repository or the logger. Name policies
`<module>.<rule>`; two modules registering the same name is a boot error, not a
silent override. (Outside a module, `$app->gate()->register()` still exists,
e.g. in a test.)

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

## Position-based roles

In this organisation, what someone may do follows from **the posting they hold**
(Dienstposten) in the org structure, not from a group in the IdP. The IdP only
says who they are and which posting is theirs.

```
 IdP (SAML)                       this API, every request
 ──────────                       ───────────────────────
 NameID: alice           ─►       token → Identity(alice, posting_id=42)
 posting_id: 42                     │
                                    ▼  OrgTreeRoleResolver
                          org_tree:  U:ministry ─┬─ U:dept-3 ─── P:42
                                                 └─ …
                          role_assignments:
                            U:ministry → reader        (inherits = 1)  ✓ applies to everything below
                            U:ministry → ministry.lead (inherits = 0)  ✗ only on the unit's own node
                            P:42       → clerk                         ✓ directly on the posting
                                    ▼
                          identity.roles = [clerk, reader]  → policies
```

How it works ([`OrgTreeRoleResolver`](../src/Auth/OrgTreeRoleResolver.php)):

- The IdP attribute named in `roles.posting_attribute` (default `posting_id`)
  carries the posting id. Ask the IAM team which attribute it is, e.g. an
  `urn:oid:…` name, and set it in config.
- Posting nodes are `P:<posting id>`; units can use any other id (`U:…`).
- A posting gets the roles assigned to its own node, plus every role marked
  `inherits` on a unit above it.
- Roles are looked up on **every request**. Moving someone to another posting,
  or withdrawing a role, takes effect immediately, without waiting for tokens to
  expire.
- `roles.source = 'org_tree'` (production): a user **without** a posting has
  **no roles**. The IdP can never grant roles by itself. `'provider'` keeps the
  IdP's/fake user's roles instead (development and tests only;
  `config:check` flags it).
- OAuth clients (`client_credentials`) keep their own (empty) roles.

The tables (`org_tree`, `roles`, `role_assignments`) belong to the
[`Org` module](../src/Modules/Org/). On MSSQL its migration only creates them
if they don't exist yet (`dbo.*`), because in production they are usually
filled by the HR/IAM sync. Different table names: `roles.tables` in config. To
source roles from somewhere else entirely (e.g. an IAM REST API), implement
`RoleResolverInterface` and bind it in `Application`.

Try it locally (sqlite):

```sql
INSERT INTO org_tree (node_id, parent_node_id, name) VALUES ('U:ministry', NULL, 'Ministry'), ('P:42', 'U:ministry', 'Clerk desk 42');
INSERT INTO roles (name) VALUES ('users.admin');
INSERT INTO role_assignments (node_id, role_id, inherits) VALUES ('P:42', 1, 0);
```

then give the fake LDAP user `'attributes' => ['posting_id' => '42']` and remove
`roles.source = provider` from `config.local.php`. `GET /org/me` shows the
result.

**Naming roles:** `<module>.<role>` (`users.admin`, `documents.read`), agreed
with whoever maintains the org tree. A role name is a contract between the org
data and the code: renaming one is a change to both.

## Notes

- Policies run **after** identity resolution and routing, so
  `request->attribute('identity')` (or null) and `request->attribute('route')`
  (the `RouteMatch`: handler and raw path parameters) are set by the time a
  policy runs.
- A denied policy returns **401** for an anonymous caller and **403** for a
  signed-in one.
- The identity comes from the bearer token only; the login session cookie is
  never consulted, so there's nothing to forge cross-site (no CSRF tokens needed).
- Enforcement lives in the Kernel's `enforcePolicies()`; policy *logic* lives in
  your policy classes. Keep policies free of side effects — they answer a
  yes/no question.
