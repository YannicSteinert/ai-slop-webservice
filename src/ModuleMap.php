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
 */
final class ModuleMap
{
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

        $enabled = array_map('strtolower', (array) $enabled);
        $known = array_map('strtolower', array_keys($modules));
        $unknown = array_diff($enabled, $known);
        if ($unknown !== []) {
            throw new LogicException('config modules.enabled names unknown module(s): ' . implode(', ', $unknown) . '.');
        }

        return array_filter(
            $modules,
            static fn (string $class, string $name) => self::isPlatform($class) || in_array(strtolower($name), $enabled, true),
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
