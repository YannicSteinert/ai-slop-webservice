<?php

declare(strict_types=1);

namespace bapersbw;

use bapersbw\Auth\AuthManager;
use bapersbw\Auth\OrgTreeRoleResolver;
use bapersbw\Auth\RateLimiter;
use bapersbw\Auth\RoleResolverInterface;
use bapersbw\Auth\Session;
use bapersbw\Auth\SessionGuard;
use bapersbw\Auth\TokenGuard;
use bapersbw\Auth\TokenStore;
use bapersbw\Container\Container;
use bapersbw\Database\Connection;
use bapersbw\Http\Request;
use bapersbw\Http\Response;
use bapersbw\Http\View;
use bapersbw\Logging\LoggerFactory;
use bapersbw\Logging\SecurityLogger;
use bapersbw\OpenApi\DocsWebservice;
use bapersbw\Policy\AuthenticatedPolicy;
use bapersbw\Policy\Gate;
use bapersbw\Policy\ScopePolicy;
use bapersbw\Policy\ProvidesPolicies;
use bapersbw\Routing\Router;
use LogicException;
use Psr\Log\LoggerInterface;

/**
 * Composition root. Wires the container, auth stack, routing and kernel from
 * config + modules so the front controller and the test client boot identically.
 */
final class Application
{
    public readonly Container $container;

    public readonly Kernel $kernel;

    private readonly Gate $gate;

    /**
     * @param array<string, mixed>        $config
     * @param array<string, class-string> $modules
     */
    public function __construct(
        array $config,
        array $modules,
        ?Session $session = null,
        ?LoggerInterface $logger = null,
    ) {
        $container = new Container();
        $this->container = $container;
        $container->instance(Container::class, $container);

        // Split logging into daily-rotated channels (application / security /
        // error). A logger injected for tests is reused for both channels so no
        // files are written; otherwise each channel gets its own rotating files.
        $logConfig = (array) ($config['logging'] ?? []);
        if ($logger !== null) {
            $securityLogger = new SecurityLogger($logger);
        } else {
            $logger = LoggerFactory::create($logConfig, 'application');
            $securityLogger = new SecurityLogger(LoggerFactory::create($logConfig, 'security'));
        }
        $container->instance(LoggerInterface::class, $logger);
        $container->instance(SecurityLogger::class, $securityLogger);

        // Lazy: the database only connects when a repository first uses it.
        $container->bind(Connection::class, static fn () => new Connection((array) ($config['database'] ?? [])));

        $sessionConfig = (array) ($config['session'] ?? []);
        $session ??= new Session(true, $sessionConfig);
        $sessionGuard = new SessionGuard(
            $session,
            (int) ($sessionConfig['idle_timeout'] ?? 1800),
            (int) ($sessionConfig['absolute_timeout'] ?? 28800),
        );

        // Failed-login / failed-client-auth throttling (auth_throttle table).
        $limiter = new RateLimiter(
            $container->get(Connection::class),
            (array) ($config['security']['throttle']['limits'] ?? []),
        );

        // Inward OAuth2: DB-backed, short-lived tokens. The Connection is lazy,
        // so the token store only hits the database when a bearer token is used.
        $oauth = (array) ($config['oauth2'] ?? []);
        $tokenStore = new TokenStore(
            $container->get(Connection::class),
            (int) ($oauth['ttl'] ?? 900),
            (int) ($oauth['code_ttl'] ?? 300),
            (int) ($oauth['refresh_ttl'] ?? 1209600),
            $securityLogger,
        );
        $tokenGuard = new TokenGuard($tokenStore);

        // Bound so autowired webservices receive them (e.g. the OAuth and Login modules).
        $container->instance(TokenStore::class, $tokenStore);
        $view = new View(array_values(array_map('strval', (array) ($config['views']['paths'] ?? []))));
        $container->instance(View::class, $view);
        $container->instance(AuthManager::class, new AuthManager((array) ($config['auth'] ?? []), $securityLogger, $view));
        $container->instance(SessionGuard::class, $sessionGuard);
        $container->instance(RateLimiter::class, $limiter);

        // Roles are re-read on every request (BSI CON.10.A2) from the org tree,
        // via the posting the IdP names for the user (see OrgTreeRoleResolver).
        // To source them elsewhere, implement RoleResolverInterface and bind it here.
        $roleConfig = (array) ($config['roles'] ?? []);
        $container->bind(
            RoleResolverInterface::class,
            static fn (Container $c) => new OrgTreeRoleResolver($c->get(Connection::class), $roleConfig),
        );

        $this->gate = new Gate();
        $this->gate->register('authenticated', new AuthenticatedPolicy());
        $this->gate->register('scope', new ScopePolicy());
        $container->instance(Gate::class, $this->gate);

        // Each module registers the policies it owns (ProvidesPolicies); they
        // are built through the container on first use.
        foreach ($modules as $class) {
            if (is_subclass_of($class, ProvidesPolicies::class)) {
                foreach ($class::policies() as $name => $policyClass) {
                    $this->gate->add($name, static fn () => $container->make($policyClass));
                }
            }
        }

        // Development: Swagger UI and the live OpenAPI documents under /openapi
        // (config openapi.serve; config:check flags it). Mounted here, not in
        // config/modules.php, so it is never documented or deployed as a module.
        $openapi = (array) ($config['openapi'] ?? []);
        if ($openapi['serve'] ?? false) {
            if (isset(array_change_key_case($modules)[DocsWebservice::MOUNT])) {
                throw new LogicException('config openapi.serve: a module is already mounted at /' . DocsWebservice::MOUNT . '.');
            }
            $container->instance(DocsWebservice::class, new DocsWebservice($modules, $view, (string) ($openapi['client_id'] ?? '')));
            $modules[DocsWebservice::MOUNT] = DocsWebservice::class;
        }

        $this->kernel = new Kernel(
            router: new Router($modules),
            container: $container,
            logger: $logger,
            session: $session,
            tokenGuard: $tokenGuard,
            gate: $this->gate,
            config: $config,
            securityLogger: $securityLogger,
            roleResolver: $container->get(RoleResolverInterface::class),
        );
    }

    public function handle(Request $request): Response
    {
        return $this->kernel->handle($request);
    }

    public function gate(): Gate
    {
        return $this->gate;
    }
}
