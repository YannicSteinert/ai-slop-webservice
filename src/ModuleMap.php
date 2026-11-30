<?php

declare(strict_types=1);

namespace bapersbw;

use LogicException;

/**
 * Decides which modules a deployment serves.
 *
 * config/modules.php lists every module of the code base. A deployment
 * mounts all {@see PlatformModule}s (login, oauth, org: the central auth,
 * user and permission handling) plus the app modules named in config
 * `modules.enabled`, or every app module when that is null:
 *
 *   central API               'modules' => ['enabled' => null]
 *   one front-end on its own  'modules' => ['enabled' => ['onboarding']]
 *
 * Both serve the same URLs (/login, /oauth, /org, /onboarding/…), so a
 * front-end moves between them by changing its API base URL only.
 *
 * A module may be split into submodules, each its own webservice class, by
 * keys with a slash. The part before the slash is the module: it is the OAuth
 * scope and the name `modules.enabled` uses, so a module's submodules are
 * always served (and granted) together:
 *
 *   'usermanagement'       => UsermanagementWebservice::class,  // /usermanagement/…
 *   'usermanagement/roles' => RolesWebservice::class,           // /usermanagement/roles/…
 */
final class ModuleMap
{
    /** The module a map key belongs to: "usermanagement/roles" → "usermanagement". */
    public static function moduleOf(string $key): string
    {
        return strtolower(explode('/', $key, 2)[0]);
    }

    /**
     * The distinct module names (scopes) of a module map.
     *
     * @param array<string, class-string> $modules
     * @return list<string>
     */
    public static function names(array $modules): array
    {
        return array_values(array_unique(array_map(self::moduleOf(...), array_keys($modules))));
    }

    /**
     * config/modules.php filtered for this deployment.
     *
     * @param array<string, mixed> $config
     * @return array<string, class-string<Webservice>>
     */
    public static function load(array $config): array
    {
        return self::forDeployment(require dirname(__DIR__) . '/config/modules.php', $config);
    }

    /**
     * @param array<string, class-string<Webservice>> $modules all modules
     * @param array<string, mixed>                    $config
     * @return array<string, class-string<Webservice>>
     */
    public static function forDeployment(array $modules, array $config): array
    {
        $enabled = $config['modules']['enabled'] ?? null;
        if ($enabled === null) {
            return $modules;
        }

        $enabled = array_map(self::moduleOf(...), (array) $enabled);
        $known = self::names($modules);
        $unknown = array_diff($enabled, $known);
        if ($unknown !== []) {
            throw new LogicException('config modules.enabled names unknown module(s): ' . implode(', ', $unknown) . '.');
        }

        return array_filter(
            $modules,
            static fn (string $class, string $name) => self::isPlatform($class) || in_array(self::moduleOf($name), $enabled, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The platform modules plus the one app module $name: that module as a
     * standalone API (used by TestClient::forModule()).
     *
     * @param array<string, class-string<Webservice>> $modules
     * @return array<string, class-string<Webservice>>
     */
    public static function standalone(array $modules, string $name): array
    {
        return self::forDeployment($modules, ['modules' => ['enabled' => [$name]]]);
    }

    /** @param class-string $class */
    public static function isPlatform(string $class): bool
    {
        return is_subclass_of($class, PlatformModule::class);
    }
}
