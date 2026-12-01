<?php

declare(strict_types=1);

namespace bapersbw;

use bapersbw\Attributes\Authorize;
use bapersbw\Attributes\Paginated;
use bapersbw\Auth\Identity;
use bapersbw\Auth\RoleResolverInterface;
use bapersbw\Auth\Session;
use bapersbw\Auth\TokenGuard;
use bapersbw\Container\Container;
use bapersbw\DataTable\DataTable;
use bapersbw\DataTable\TableQuery;
use bapersbw\Exceptions\HttpException;
use bapersbw\Exceptions\ValidationException;
use bapersbw\Http\Request;
use bapersbw\Http\Response;
use bapersbw\Logging\SecurityLogger;
use bapersbw\ModuleMap;
use bapersbw\Policy\Gate;
use bapersbw\Routing\RouteMatch;
use bapersbw\Routing\Router;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * Handles a request end to end:
 *
 *   1. resolve the identity from the bearer token (the only API credential)
 *      and refresh its roles from the source of truth;
 *   2. route to a module + attribute route (stored as the `route` attribute);
 *   3. enforce the route's #[Authorize] policies — or, when it has none and is
 *      not #[AllowAnonymous], require an authenticated identity (deny by default) —
 *      and require the token's scope for the module (scope = module name);
 *   4. invoke the handler, binding arguments from the path and container;
 *   5. normalise the result and any HttpException into a Response, and stamp
 *      the security and CORS headers on it;
 *   6. persist the session, if the login flow used one.
 *
 * The session cookie is never an API credential: it only carries the login
 * handshake (SAML/LDAP → /oauth/authorize), which reads it explicitly. As the
 * browser never attaches a bearer token on its own, cross-site request forgery
 * against the API is impossible by construction (BSI CON.10.A15).
 *
 * Steps 1, 2 and 4 used to be separate middleware; they are folded in here to
 * keep the framework small. New cross-cutting behaviour is added by editing
 * this flow.
 */
final class Kernel
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly Router $router,
        private readonly Container $container,
        private readonly LoggerInterface $logger,
        private readonly Session $session,
        private readonly TokenGuard $tokenGuard,
        private readonly Gate $gate,
        private readonly array $config = [],
        private readonly ?SecurityLogger $securityLogger = null,
        private readonly ?RoleResolverInterface $roleResolver = null,
    ) {
    }

    private function security(): LoggerInterface
    {
        return $this->securityLogger ?? $this->logger;
    }

    public function handle(Request $request): Response
    {
        $requestId = bin2hex(random_bytes(8));
        $request = $request->withAttribute('request_id', $requestId);
        $startedAt = microtime(true);

        $this->logger->debug('Request received', [
            'request_id' => $requestId,
            'method' => $request->method,
            'path' => $request->path,
        ]);

        $response = $this->process($request);
        $this->session->save(); // no-op unless the login flow started it

        $this->logger->info('Request handled', [
            'request_id' => $requestId,
            'method' => $request->method,
            'path' => $request->path,
            'status' => $response->getStatus(),
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 1),
        ]);

        return $response;
    }

    private function process(Request $request): Response
    {
        // CORS preflight: answer OPTIONS here, before routing. Routes only
        // declare GET/POST, so an OPTIONS would otherwise 405 with no CORS
        // headers and the browser would block the real request.
        if ($request->method === 'OPTIONS' && $request->header('access-control-request-method') !== null) {
            return $this->applySecurityHeaders($request, $this->applyCors($request, new Response('', 204)));
        }

        try {
            $request = $this->authenticate($request);

            $match = $this->router->match($request);
            // Policies and handlers can read the matched route (handler, path
            // parameters) — e.g. an ownership policy checks {id} against the caller.
            $request = $request->withAttribute('route', $match);
            $this->enforcePolicies($match, $request);

            $response = $this->dispatch($match, $request);
        } catch (HttpException $e) {
            $response = $this->renderHttpException($e, $request);
        } catch (Throwable $e) {
            $response = $this->renderThrowable($e, $request);
        }

        return $this->applySecurityHeaders($request, $this->applyCors($request, $response));
    }

    /**
     * Attach the caller's identity from the bearer token. The identity's roles
     * are re-read on every request, so a withdrawn role takes effect
     * immediately rather than when the token expires.
     */
    private function authenticate(Request $request): Request
    {
        $identity = $this->tokenGuard->resolve($request);
        if ($identity === null) {
            return $request;
        }

        if ($this->roleResolver !== null) {
            $roles = $this->roleResolver->rolesFor($identity);
            if (is_array($roles)) {
                $identity = $identity->withRoles(array_values($roles));
            }
        }

        return $request->withAttribute('identity', $identity);
    }

    /**
     * Baseline response headers (BSI CON.10.A14 / APP.3.1.A21). The API serves
     * JSON, so the defaults are as tight as possible; a response that needs a
     * different policy (the HTML login form) sets its own CSP first.
     */
    private function applySecurityHeaders(Request $request, Response $response): Response
    {
        $headers = $response->getHeaders();
        $defaults = [
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];

        foreach ($defaults as $name => $value) {
            if (!isset($headers[$name])) {
                $response->withHeader($name, $value);
            }
        }

        $hsts = (int) ($this->config['security']['hsts_max_age'] ?? 31536000);
        if ($request->secure && $hsts > 0) {
            $response->withHeader('Strict-Transport-Security', 'max-age=' . $hsts . '; includeSubDomains');
        }

        return $response;
    }

    /**
     * Stamp CORS headers onto a response when the request carries an allowed
     * Origin. Preflight (OPTIONS) responses also get the method/header/max-age
     * headers the browser needs to permit the follow-up request.
     */
    private function applyCors(Request $request, Response $response): Response
    {
        $origin = $request->header('origin');
        if ($origin === null) {
            return $response; // same-origin or non-browser client: nothing to do
        }

        $cors = (array) ($this->config['cors'] ?? []);
        $allowed = (array) ($cors['allowed_origins'] ?? []);
        $credentials = (bool) ($cors['allow_credentials'] ?? false);

        $allowOrigin = match (true) {
            in_array('*', $allowed, true) => $credentials ? $origin : '*',
            in_array($origin, $allowed, true) => $origin,
            default => null,
        };

        if ($allowOrigin === null) {
            // Origin not allow-listed: send no CORS headers so the browser blocks it.
            return $response;
        }

        $response->withHeader('Access-Control-Allow-Origin', $allowOrigin);
        $response->withHeader('Vary', 'Origin');
        if ($credentials) {
            $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if ($request->method === 'OPTIONS') {
            $response->withHeader(
                'Access-Control-Allow-Methods',
                implode(', ', (array) ($cors['allowed_methods'] ?? ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'])),
            );

            $allowHeaders = ($cors['allowed_headers'] ?? null) !== null
                ? implode(', ', (array) $cors['allowed_headers'])
                : (string) $request->header('access-control-request-headers', '');
            if ($allowHeaders !== '') {
                $response->withHeader('Access-Control-Allow-Headers', $allowHeaders);
            }

            $response->withHeader('Access-Control-Max-Age', (string) ($cors['max_age'] ?? 600));
        }

        return $response;
    }

    private function enforcePolicies(RouteMatch $match, Request $request): void
    {
        $policies = $match->policies;

        // Deny by default (BSI CON.10.A2): a route without policies still needs
        // an authenticated caller unless it explicitly opts out.
        if ($policies === [] && !$match->anonymous) {
            $policies = [new Authorize('authenticated')];
        }

        foreach ($policies as $authorize) {
            if (!$this->gate->allows($authorize->policy, $request, $authorize->arguments)) {
                $this->security()->warning('Authorization denied by policy {policy}', [
                    'request_id' => $request->attribute('request_id'),
                    'policy' => $authorize->policy,
                    'path' => $request->path,
                ]);

                // Don't reveal which policy failed (BSI CON.10.A10); it is logged.
                throw $request->attribute('identity') instanceof Identity
                    ? new HttpException(403, 'Forbidden.')
                    : new HttpException(401, 'Authentication required.', ['WWW-Authenticate' => 'Bearer']);
            }
        }

        $this->enforceModuleScope($match, $request);
    }

    /**
     * Scope = module name: a token may call a module only if its client was
     * granted the scope named after it ("documents" for /documents/…). Roles
     * limit the user; this limits the app. Anonymous routes and platform
     * modules (login, oauth, org) need no scope. Switched off with oauth2.require_module_scope = false.
     */
    private function enforceModuleScope(RouteMatch $match, Request $request): void
    {
        $identity = $request->attribute('identity');
        if ($match->anonymous
            || ModuleMap::isPlatform($match->webserviceClass) // sign-in, tokens, the user's roles: any app
            || !$identity instanceof Identity
            || !($this->config['oauth2']['require_module_scope'] ?? true)
            || $identity->hasScope($match->module)
        ) {
            return;
        }

        $this->security()->warning('Authorization denied: token lacks scope {scope}', [
            'request_id' => $request->attribute('request_id'),
            'scope' => $match->module,
            'subject' => $identity->id,
            'path' => $request->path,
        ]);

        throw new HttpException(403, 'Forbidden.');
    }

    private function dispatch(RouteMatch $match, Request $request): Response
    {
        /** @var Webservice $webservice */
        $webservice = $this->container->get($match->webserviceClass);
        $webservice->withContext($request, $this->container);

        $method = new ReflectionMethod($webservice, $match->handlerMethod);
        $arguments = $this->resolveArguments($method, $match->parameters, $request);

        $result = $method->invokeArgs($webservice, $arguments);

        return match (true) {
            $result instanceof Response => $result,
            $result === null => new Response('', 204),
            default => Response::json($result),
        };
    }

    /**
     * Bind handler arguments by name from the path (cast to the declared scalar
     * type), the Request and the caller's Identity by type hint, a TableQuery
     * from the query string (#[Paginated]), or the container for other
     * classes. A non-nullable Identity on a route that allows anonymous callers
     * answers 401 when no one is signed in.
     *
     * @param array<string, string> $parameters
     * @return list<mixed>
     */
    private function resolveArguments(ReflectionMethod $method, array $parameters, Request $request): array
    {
        $arguments = [];

        foreach ($method->getParameters() as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();

            if (array_key_exists($name, $parameters)) {
                $arguments[] = $this->cast($parameters[$name], $type);
            } elseif ($type instanceof ReflectionNamedType && $type->getName() === Request::class) {
                $arguments[] = $request;
            } elseif ($type instanceof ReflectionNamedType && $type->getName() === Identity::class) {
                $identity = $request->attribute('identity');
                if (!$identity instanceof Identity && !$type->allowsNull()) {
                    throw new HttpException(401, 'Authentication required.', ['WWW-Authenticate' => 'Bearer']);
                }
                $arguments[] = $identity instanceof Identity ? $identity : null;
            } elseif ($type instanceof ReflectionNamedType && $type->getName() === TableQuery::class) {
                $arguments[] = TableQuery::fromRequest($request, self::paginatedTable($method));
            } elseif ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $arguments[] = $this->container->get($type->getName());
            } elseif ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } else {
                $arguments[] = null;
            }
        }

        return $arguments;
    }

    /** The DataTable named by the handler's #[Paginated], for a TableQuery argument. */
    private static function paginatedTable(ReflectionMethod $method): DataTable
    {
        $attribute = $method->getAttributes(Paginated::class)[0] ?? null;
        if ($attribute === null) {
            throw new \LogicException("{$method->class}::{$method->name}() takes a TableQuery but has no #[Paginated(...)].");
        }

        return new ($attribute->newInstance()->table)();
    }

    /**
     * Cast a path parameter to the handler's declared type. A value that isn't
     * of that type is rejected with 400 rather than coerced (BSI CON.10.A8:
     * "/users/abc/show" must not silently become user 0).
     */
    private function cast(string $value, ?ReflectionNamedType $type): mixed
    {
        if (!$type instanceof ReflectionNamedType || !$type->isBuiltin()) {
            return $value;
        }

        $cast = match ($type->getName()) {
            'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            default => $value,
        };

        if ($cast === null) {
            throw new HttpException(400, 'Invalid path parameter.');
        }

        return $cast;
    }

    private function renderHttpException(HttpException $e, Request $request): Response
    {
        $status = $e->getStatusCode();
        $message = $e->getMessage() !== '' ? $e->getMessage() : 'Error';

        // Server-side failures can carry configuration details (LDAP host, SAML
        // setup, missing policy names); those go to the log, never to the client
        // outside debug mode (BSI CON.10.A10, APP.3.1.A12).
        $clientMessage = $status >= 500 && !($this->config['debug'] ?? false) ? 'Internal Server Error' : $message;

        // Authentication/authorization failures and lockouts belong in the
        // security log; other 4xx/5xx stay in the application log (5xx also
        // reaches the error log).
        $securityRelevant = in_array($status, [401, 403, 429], true);
        $level = match (true) {
            $status >= 500 => 'error',
            $securityRelevant => 'warning',
            default => 'info',
        };
        $logger = $securityRelevant ? $this->security() : $this->logger;
        $logger->log($level, 'Request failed with {status}: {message}', [
            'request_id' => $request->attribute('request_id'),
            'path' => $request->path,
            'status' => $status,
            'message' => $message,
        ]);

        $payload = ['error' => $clientMessage, 'status' => $status];
        if ($e instanceof ValidationException) {
            $payload['errors'] = $e->errors();
        }

        $response = Response::json($payload, $status);
        foreach ($e->getHeaders() as $name => $value) {
            $response->withHeader($name, $value);
        }

        return $response;
    }

    private function renderThrowable(Throwable $e, Request $request): Response
    {
        $this->logger->error('Unhandled exception: {message}', [
            'request_id' => $request->attribute('request_id'),
            'path' => $request->path,
            'message' => $e->getMessage(),
            'exception' => $e::class,
            'file' => $e->getFile() . ':' . $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);

        $payload = ['error' => 'Internal Server Error', 'status' => 500];
        if ($this->config['debug'] ?? false) {
            $payload['message'] = $e->getMessage();
            $payload['exception'] = $e::class;
        }

        return Response::json($payload, 500);
    }
}
