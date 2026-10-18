# Architecture

The framework is intentionally small: a handful of plain classes, no hidden
magic. This page explains how a request becomes a response and what each core
class does.

## The request lifecycle

```
public/index.php
   └─ Application (composition root: wires everything from config)
        └─ Kernel::handle(Request)
             1. assign a request_id
             2. CORS preflight?  — answer OPTIONS immediately (204 + CORS headers)
             3. resolve identity  — TokenGuard (bearer token; the only API credential)
                                    + roles re-read via RoleResolverInterface (org tree)
             4. Router::match()    — module → attribute route (stored as the `route` attribute)
             5. enforce policies   — each #[Authorize] checked via the Gate (none = authenticated)
             6. dispatch           — instantiate the webservice, bind args, invoke
             7. normalise result   — Response / null(204) / value(JSON)
             8. apply CORS headers to the response
             (logging + exception→HTTP mapping wrap the whole flow)
```

These steps live directly in [`src/Kernel.php`](../src/Kernel.php). There is no
middleware layer — it was removed to keep the framework small. To add a new
cross-cutting concern (rate limiting, request metrics, …), you edit the
`process()` method in the Kernel. Read it top to bottom; it is short.

## CORS

Browsers send an `OPTIONS` preflight before a cross-origin request that carries
an `Authorization` header or a JSON body (e.g. `POST /oauth/token` from a
front-end on another origin). The Kernel answers that preflight itself (routes
only declare GET/POST, so it would otherwise 405) and stamps CORS headers on
every response whose request carries an allowed `Origin`. Config
(`config/config.php` → `cors`):

```php
'cors' => [
    'allowed_origins' => ['http://localhost:5173'], // explicit list, or ['*'] for any
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_headers' => null,       // null = reflect the preflight's requested headers
    'allow_credentials' => false,    // the API uses bearer tokens, never cookies cross-origin
    'max_age' => 600,
],
```

An origin that isn't allow-listed simply receives no CORS headers, so the
browser blocks it. In production, list every front-end's origin in the
server's `config.local.php` (`config:check` rejects `'*'` and plain HTTP). See
[Front-end Integration](frontend-integration.md).

## The core classes

| Class | File | Responsibility |
|---|---|---|
| `Application` | [src/Application.php](../src/Application.php) | Composition root. Builds the container, logger, session, guards, gate, router and kernel from config. |
| `Kernel` | [src/Kernel.php](../src/Kernel.php) | Runs the lifecycle above for one request. |
| `Router` | [src/Routing/Router.php](../src/Routing/Router.php) | Holds the module map; loads `#[Route]` attributes (cached); matches a request to a `RouteMatch`. |
| `RouteMatch` | [src/Routing/RouteMatch.php](../src/Routing/RouteMatch.php) | The matched handler + extracted path params + its policies. |
| `Webservice` | [src/Webservice.php](../src/Webservice.php) | Base class every module extends; holds the request/container and offers response helpers. |
| `Container` | [src/Container/Container.php](../src/Container/Container.php) | Tiny DI container with constructor autowiring. |
| `Request` / `Response` | [src/Http/](../src/Http/) | Immutable-ish HTTP value objects. |
| `Gate` | [src/Policy/Gate.php](../src/Policy/Gate.php) | Policy registry; the Kernel asks it to authorize routes. Module policies are registered lazily. |
| `RoleResolverInterface` | [src/Auth/](../src/Auth/OrgTreeRoleResolver.php) | Decides a user's current roles (default: from the org tree). |
| `Hydrator` | [src/Database/Hydrator.php](../src/Database/Hydrator.php) | Rows → typed readonly entities. |
| `ModuleMap` / `PlatformModule` | [src/ModuleMap.php](../src/ModuleMap.php) | Which modules this deployment serves: the platform always, app modules per `modules.enabled`. |

## Composition root: `Application`

`Application` is the only place objects are wired together. Its constructor:

```php
new Application(
    array $config,          // from config/config.php
    array $modules,         // from config/modules.php
    ?Session $session = null,     // override for tests (in-memory)
    ?LoggerInterface $logger = null,
);
```

It:

1. creates the `Container` and registers itself into it;
2. builds the `LoggerInterface` and `SecurityLogger` (file loggers via [`LoggerFactory`](../src/Logging/LoggerFactory.php));
3. builds the `Session`, `SessionGuard`, `RateLimiter`, `TokenStore` and `TokenGuard`;
4. binds `AuthManager`, `SessionGuard`, `TokenStore`, `RateLimiter` and a lazy
   `Connection` into the container (so autowired webservices and repositories
   can receive them);
5. binds the `RoleResolverInterface` ([`OrgTreeRoleResolver`](../src/Auth/OrgTreeRoleResolver.php):
   roles from the user's posting in the org tree, re-read on every request);
6. creates the `Gate`, registers the built-in `authenticated` policy, then the
   policies of every module that implements `ProvidesPolicies`;
7. constructs the `Kernel` with all of the above.

`$app->handle($request)` delegates to the Kernel. `$app->gate()` exposes the
gate (see [Authorization](authorization.md)).

The front controller is therefore tiny — see [`public/index.php`](../public/index.php):

```php
$app = new Application(
    require __DIR__ . '/../config/config.php',
    require __DIR__ . '/../config/modules.php',
);
$app->handle(Request::fromGlobals())->send();
```

## The dependency container

[`Container`](../src/Container/Container.php) does two things:

- **Explicit bindings** — `bind($id, $factory)` (lazy, memoised) and
  `instance($id, $obj)` (ready object). Used by `Application` for services that
  need construction arguments (e.g. the `Connection` from config).
- **Autowiring** — `get($class)` / `make($class)` reflects a class's constructor
  and resolves each type-hinted parameter recursively, falling back to default
  values. This is how a module's webservice receives its dependencies without
  any wiring: the Kernel calls `container->get(TheWebservice::class)` and the
  container figures out the constructor.

> Rule of thumb: if a class's dependencies are all other classes (or have
> defaults), autowiring just works. If it needs scalars/config, add a `bind()`
> in `Application`.

See [Dependency injection in practice](creating-a-webservice.md#step-4--the-webservice).

## Error handling

Throw a [`HttpException`](../src/Exceptions/HttpException.php) with a status code
anywhere in a handler (or the layers it calls) and the Kernel turns it into a
clean JSON error response with the right status (and any headers, e.g. `Allow`
on a 405). Any *other* uncaught `Throwable` becomes a 500; the message/exception
class are included only when `config['debug']` is true. Both are logged — see
[Logging](logging.md).

```php
use bapersbw\Exceptions\HttpException;

throw new HttpException(404, 'Widget not found.');
ValidationException::throwIf(['name' => 'Required.']); // 422 + {"errors": {"name": "Required."}}
```

Every error response has the same JSON shape, `{"error": "…", "status": n}`
(plus `errors` for 422), which every front-end can rely on.

## Why it's shaped this way

- **Platform + app modules.** Sign-in, tokens and roles live once, in the
  platform modules (`PlatformModule`: login, oauth, org). Each front-end's
  backend is an app module that owns its routes, data access, policies and
  migrations and depends on nothing but the core, so it can be served by the
  central API or deployed on its own ([`ModuleMap`](../src/ModuleMap.php),
  config `modules.enabled`), and one developer can own it.
- **Resolution vs. enforcement are separate.** The Kernel *resolves* who you are
  (identity) but never rejects on its own; rejecting is a *policy* decision. This
  keeps auth flexible and testable.
- **Small over clever.** One orchestrator, plain value objects, a minimal
  container. You can hold the whole thing in your head.
