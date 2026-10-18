# Webservice

The organisation's **central API**: one lightweight PHP 8.3 service behind all
of its React front-ends.

- **Sign-in at the organisation's IdP** (SAML; LDAP as a fallback). Front-ends
  get tokens through **OAuth2** (authorization code + PKCE); other services use
  client credentials.
- **Roles follow the org structure**: the IdP names the user's posting, the
  roles come from the org tree for that posting, re-read on every request.
- **Deny by default**: every route needs a bearer token unless it is marked
  `#[AllowAnonymous]`; finer rules are policies.
- **One module per front-end**: each app module (`onboarding`, `documents`, …)
  is the complete API for one React app: its own routes, entities, SQL,
  policies, migrations and tests, owned by one developer. Sign-in, tokens and
  roles are handled centrally by the platform modules (`login`, `oauth`, `org`).
- **Central or standalone**: one server serves every module, or a module runs
  on its own (platform + it) with the same URLs (`modules.enabled`).
- Hardened along BSI IT-Grundschutz CON.10 / APP.3.1 ([docs/security.md](docs/security.md)).
- Two runtime dependencies (`onelogin/php-saml`, `psr/log`); `vendor/` is committed.

## Quick start (developer machine)

```bash
composer install
cp config/config.local.php.example config/config.local.php
php -d extension=pdo_sqlite bin/console migrate
composer check                                          # lint + tests
php -d extension=pdo_sqlite -S 127.0.0.1:8080 -t public
```

Sign in at <http://127.0.0.1:8080/login> as `devuser` / `secret`.

## What a module looks like

```php
// src/Modules/Users/UsersWebservice.php   (mounted at /users via config/modules.php)
final class UsersWebservice extends Webservice implements ProvidesPolicies
{
    public function __construct(private readonly UsersRepository $users) {}

    public static function policies(): array
    {
        return ['users.view' => ViewUserPolicy::class];      // self, or role users.admin
    }

    #[Authorize('users.view')]
    #[Route('GET', '/{id:\d+}')]                              // GET /users/42
    public function show(int $id): User                       // → {"id":42,"username":"…","created_at":"…"}
    {
        return $this->users->get($id) ?? throw new HttpException(404, 'User not found.');
    }
}
```

## Documentation

| | |
|---|---|
| [docs/README.md](docs/README.md) | start here: the mental model and the table of contents |
| [Creating a Webservice](docs/creating-a-webservice.md) | build a module end to end; the conventions every module follows |
| [Front-end Integration](docs/frontend-integration.md) | connect a React app: login, tokens, errors, logout |
| [Authorization](docs/authorization.md) | policies and position-based roles |
| [Deployment](docs/deployment.md) | putting it on a server; `config:check` |
| [CONTRIBUTING.md](CONTRIBUTING.md) | branches, reviews, ownership, conventions |

## Console

```bash
php bin/console migrate | migrate:status | migrate:rollback
php bin/console oauth:client:create:public "<app>" <redirect_uri>...   # a React app
php bin/console oauth:client:create "<service>" [redirect_uri...]       # a server-side caller
php bin/console oauth:client:list | oauth:client:delete <client_id>
php bin/console oauth:purge                                              # cron: expired tokens/counters
php bin/console config:check                                             # production readiness
```
