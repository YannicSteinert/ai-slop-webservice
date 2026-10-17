# Logging

Logging is **PSR-3** (`Psr\Log\LoggerInterface`), backed by the built-in
[`FileLogger`](../src/Logging/FileLogger.php) (about 100 lines, no extra
dependency) and built by [`LoggerFactory`](../src/Logging/LoggerFactory.php).
Instead of one file, logs are split into three **daily** channels, each kept
for `max_files` days:

| File | Channel | What |
|---|---|---|
| `application-YYYY-MM-DD.log` | application | request lifecycle + your own app logging |
| `security-YYYY-MM-DD.log` | security | logins, login/auth failures, lockouts, policy denials, 401/403/429 |
| `error-YYYY-MM-DD.log` | error | every `ERROR` record, from any channel (consolidated) |

Every channel copies `ERROR` and worse to the error log, so an error appears
**both** in its own channel's file and in the consolidated error log. The error
file only appears once something logs at `ERROR`. Files older than `max_files`
days are deleted, so logs can't fill the disk (BSI CON.10.A17).

Two PSR-3 loggers are wired: the default `LoggerInterface` (application channel)
and [`SecurityLogger`](../src/Logging/SecurityLogger.php) (security channel).
Auth-related classes type-hint `SecurityLogger` so the container autowires the
security channel into them; everything else gets `LoggerInterface`.

## Configuration

[`config/config.php`](../config/config.php) → `logging`:

```php
'logging' => [
    'dir'       => dirname(__DIR__) . '/storage/logs', // directory for the rotating files
    'level'     => 'info',   // minimum level written: debug|info|notice|warning|error|…
    'max_files' => 14,       // days of history kept per channel (0 = keep all)
],
```

`level` filters out anything below it. Keep `info` in production: `debug`
records request details you don't need to retain. To log to a single stream
instead of daily files (e.g. containers), set `'path' => 'php://stderr'`; that
takes precedence over `dir`.

## Request correlation

The Kernel assigns every request a short `request_id` and includes it in each
log record for that request, so you can trace one request across all its lines.
The line format is `[time] channel.LEVEL: message {context}`; the channel name
(`application` / `security`) tells you which file it came from:

```
[2026-10-17T17:43:56.014290+00:00] security.INFO: Login succeeded via ldap {"request_id":"4e48…","subject":"devuser","type":"user"}
[2026-10-17T17:43:56.014540+00:00] security.WARNING: Request failed with 401: Authentication required. {"request_id":"09f5…","path":"/users"}
```

Messages use PSR-3 `{placeholder}` interpolation from the context array; used
keys are dropped from the JSON. Control characters in messages (line breaks,
terminal escapes) are written escaped, so a logged user name can't forge extra
log lines.

## Where the framework logs

| Point | Channel | Level | Message |
|---|---|---|---|
| request start | application | `debug` | `Request received` (method, path) |
| request end | application | `info` | `Request handled` (status, `duration_ms`) |
| handled `HttpException` 4xx (non-auth) | application | `info` | `Request failed with {status}` |
| handled `HttpException` 401/403/429 | security | `warning` | `Request failed with {status}` |
| handled `HttpException` 5xx | application (+ error) | `error` | `Request failed with {status}` |
| uncaught `Throwable` | application (+ error) | `error` | `Unhandled exception` (class, file:line, trace) |
| login success | security | `info` | `Login succeeded via {provider}` |
| login failure | security | `warning` | `Login failed via {provider}` |
| login lockout | security | `warning` | `Login locked out via {provider}` |
| SAML response rejected | security | `warning` | `SAML response rejected …` / `SAML authentication failed` |
| logout | security | `info` | `User logged out` |
| policy denial | security | `warning` | `Authorization denied by policy {policy}` |
| OAuth client auth failure | security | `warning` | `OAuth client authentication failed` |
| OAuth client lockout | security | `warning` | `OAuth client {client} locked out` |
| OAuth code issued / token revoked | security | `info` | `OAuth code issued …` / `OAuth token revoked …` |
| migration applied | (console stream) | `info` | `Migrated {module}/{name}` |

The most valuable one: **uncaught exceptions are logged with a full stack trace
before** the client receives its clean 500.

## Logging from your own code

Inject `Psr\Log\LoggerInterface` — it's bound in the container and autowires:

```php
use Psr\Log\LoggerInterface;

final class ProductsWebservice extends Webservice
{
    public function __construct(private readonly LoggerInterface $logger) {}

    #[Route('POST', '/')]
    public function store(): Response
    {
        $this->logger->info('Product created {name}', ['name' => $name]);
        // ...
    }
}
```

(Constructor params default to a `NullLogger` in classes like `LoginWebservice`
so they stay usable standalone; the container supplies the real one in the app.)

For **security-relevant** events (authentication, authorization, access), inject
[`SecurityLogger`](../src/Logging/SecurityLogger.php) instead — it's the same
PSR-3 API but routes to the security channel:

```php
use bapersbw\Logging\SecurityLogger;

public function __construct(private readonly SecurityLogger $security) {}
// $this->security->warning('Suspicious thing {id}', ['id' => $id]);
```

## Swapping the logger

Bind your own PSR-3 logger before constructing the app, or pass it in:

```php
$app = new Application($config, $modules, logger: $myLogger);   // any PSR-3 logger, e.g. Monolog
```

Everything that logs depends only on `LoggerInterface`, so nothing else changes.
In tests, a `NullLogger` is used by default; pass a capturing logger to assert on
output — see [Testing](testing.md).
