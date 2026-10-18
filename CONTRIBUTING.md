# Working on this project

How the team works on the central API, so four people can change it at the
same time without stepping on each other, and a fifth can join next year and
find their way. New here? Start with [docs/README.md](docs/README.md).

## Setup (once)

```bash
git clone git@github.com:YannicSteinert/ai-slop-webservice.git webservice && cd webservice
composer install                                   # vendor/ is committed, so this only verifies it
cp config/config.local.php.example config/config.local.php
php -d extension=pdo_sqlite bin/console migrate    # local sqlite database
composer check                                     # lint + tests: must be green before you start
php -d extension=pdo_sqlite -S 127.0.0.1:8080 -t public
```

Use an editor that reads `.editorconfig` (PhpStorm, VS Code with the
EditorConfig extension). Files are LF everywhere (`.gitattributes`).

## Branches and pull requests

- `main` is always deployable. Nobody pushes to it directly.
- One branch per change: `feature/<module>-<what>`, `fix/<what>`,
  e.g. `feature/onboarding-documents`.
- Open a pull request early (as a draft if needed). **Every PR is reviewed by
  one other developer**; changes to `src/` outside `src/Modules/` (the
  framework core, security-relevant) by two.
- CI (`.github/workflows/ci.yml`) runs `composer check` and `composer audit`;
  a red PR is not merged.
- Squash-merge, with the PR title as the commit message (`Onboarding: upload documents`).

## Who owns what

Each module (`src/Modules/<Name>/`) has an **owner**, the person who reviews
its changes and knows its rules. Keep the list here current; if you add a
`.github/CODEOWNERS` file, GitHub requests those reviews automatically.

| Area | Owner | Notes |
|---|---|---|
| Framework core (`src/*` outside `Modules/`) | _tbd_ | security-relevant, two reviews |
| `Login`, `OAuth` (authentication) | _tbd_ | security-relevant, two reviews |
| `Org` (position-based roles) | _tbd_ | coordinate schema changes with the IAM/HR sync |
| `Users` | _tbd_ | reference module, keep it exemplary |
| _new modules_ | whoever creates it | |

Working in your own module touches only your module folder, one line in
`config/modules.php`, and your test file, so parallel work rarely conflicts.

**One front-end, one app module.** An app module must never use another
module's classes or tables (CI fails if it does, `tests/standalone_test.php`),
so it can always be deployed on its own. Auth, users and permissions are the
platform's job (`login`, `oauth`, `org`); app modules only ask for roles via
`#[Authorize]` and policies.

## Where things go

The short version (the long one, with examples, is
[Creating a Webservice](docs/creating-a-webservice.md)):

| What | Where |
|---|---|
| a new API area | a new module `src/Modules/<Name>/` + one line in `config/modules.php` |
| HTTP: routes, input validation, responses | `<Name>Webservice.php` |
| SQL | `<Name>Repository.php` (always bind values with `?`) |
| the data of a row | a `final readonly class` entity |
| "may this caller do this?" | a policy in `<Name>/Policies/`, registered in `policies()` |
| business logic across several repositories | `<Name>Service.php` in the module |
| schema | `<Name>/Migrations/M####_*.php` (numbering per module; never edit a merged one) |
| config values | `config/config.php` with a safe production default; per-machine values in `config.local.php` |
| tests | `tests/<name>_test.php` |

Don't put things in the framework core (`src/` outside `Modules/`) unless every
module needs them. Talk to the core owner first.

## Conventions

- `declare(strict_types=1);`, PSR-12 style, `final` classes, `readonly`
  where possible, typed everything.
- Names: modules and URL segments are plural nouns (`users`, `documents`);
  policies are `<module>.<rule>` (`documents.edit`); roles from the org tree
  are `<module>.<role>` (`documents.admin`), agreed with whoever maintains the
  org tree.
- JSON is `snake_case`. Dates are ISO 8601. Errors go through `HttpException` /
  `ValidationException`, never hand-built error arrays.
- Every new route gets at least three tests: unauthenticated → 401,
  unauthorized → 403, happy path. Plus validation (422) where there's input.
- No secrets, hostnames or personal data in the repository or in logs above
  `info`.

## Before you open a PR

- [ ] `composer check` is green
- [ ] new routes: deny-by-default respected; any `#[AllowAnonymous]` is justified in the PR
- [ ] new tables: migration for sqlite **and** MSSQL, `down()` works
- [ ] docs updated if behaviour or config changed (`docs/`, and the module's class comment)
- [ ] a front-end-visible change (route, response shape, error) is announced to the app teams

## Releasing

See [docs/deployment.md](docs/deployment.md). In short: tag `main`
(`v2026.10.1`), `git pull` on the server, `php bin/console migrate`,
`php bin/console config:check`, smoke test.
