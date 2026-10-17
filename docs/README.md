# Developer Documentation

Welcome. This is a small, module-based PHP web service framework. Every feature
area is a **module**: a self-contained API with its own routes, data access and
migrations — think one microservice per module, all served by one app.

If you only read one page, read **[Creating a Webservice](creating-a-webservice.md)** —
it walks through building a new module end to end.

## Contents

1. [Getting Started](getting-started.md) — install, run, test, project layout
2. [Architecture](architecture.md) — the request lifecycle and how the pieces fit
3. [Creating a Webservice](creating-a-webservice.md) — build a module step by step
4. [Routing](routing.md) — attribute routes, path parameters, argument binding
5. [Authentication](authentication.md) — SAML/LDAP login, sessions, OAuth2 tokens
6. [Authorization & Policies](authorization.md) — `#[Authorize]` and the `Gate`
7. [Database & Repositories](database.md) — the `Connection` and `Repository`
8. [Migrations](migrations.md) — module-owned schema changes + the console
9. [Logging](logging.md) — PSR-3 logging and where it happens
10. [Testing](testing.md) — the `TestClient` and the test runner
11. [Deployment](deployment.md) — production checklist (config, migrations, web root)
12. [Security & BSI](security.md) — how the BSI IT-Grundschutz requirements (CON.10, APP.3.1) are met

## The 60-second mental model

A request flows through one object, the **Kernel**:

```
Request → Kernel
   1. resolve the identity   (bearer token only; roles re-read)
   2. route                  (module → attribute route)
   3. enforce policies        (#[Authorize] via the Gate; none = must be authenticated)
   4. invoke the handler      (bind args from the path + container)
   5. return a Response       (security headers, logging around the whole thing)
```

The URL is read as `/{module}/{...rest}`. The first segment picks a **module**
(a `Webservice` subclass) from [`config/modules.php`](../config/modules.php);
the rest is matched against that class's `#[Route]` methods.

Everything is wired once in [`Application`](../src/Application.php) (the
composition root) and handed to the `Kernel`. There is no hidden magic — when in
doubt, open `src/Kernel.php` and read the `handle()`/`process()` methods top to
bottom.

## Conventions used in these docs

- Namespaces are rooted at `bapersbw\` → `src/` (PSR-4).
- File references like [`src/Kernel.php`](../src/Kernel.php) are clickable.
- Code snippets are complete enough to copy; trim the comments as you like.
