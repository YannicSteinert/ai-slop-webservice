<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\ModuleMap;
use bapersbw\Modules\Users\UsersRepository;
use bapersbw\Testing\TestClient;

/**
 * Every app module is a complete API for its front-end and must be able to run
 * on its own: with the platform (login, oauth, org) and nothing else. These
 * tests check that for every module in config/modules.php, so a new module is
 * covered the moment it is registered.
 */

function all_modules(): array
{
    return require dirname(__DIR__) . '/config/modules.php';
}

/** @return array<string, class-string> */
function app_modules(): array
{
    return array_filter(all_modules(), static fn (string $class) => !ModuleMap::isPlatform($class));
}

test('login, oauth and org form the platform', function (): void {
    $platform = array_keys(array_filter(all_modules(), ModuleMap::isPlatform(...)));
    sort($platform);

    assert_same(['login', 'oauth', 'org'], $platform);
});

test('modules.enabled = null serves every module (the central API)', function (): void {
    assert_same(all_modules(), ModuleMap::forDeployment(all_modules(), ['modules' => ['enabled' => null]]));
});

test('modules.enabled serves the listed app modules plus the whole platform', function (): void {
    $served = array_keys(ModuleMap::forDeployment(all_modules(), ['modules' => ['enabled' => ['users']]]));
    sort($served);

    assert_same(['login', 'oauth', 'org', 'users'], $served);
    assert_same(['login', 'oauth', 'org'], array_keys(ModuleMap::forDeployment(all_modules(), ['modules' => ['enabled' => []]])));
});

test('an unknown module in modules.enabled is a boot error', function (): void {
    assert_throws(LogicException::class, fn () => ModuleMap::forDeployment(all_modules(), ['modules' => ['enabled' => ['nope']]]));
});

test('every app module boots on its own, with only the platform', function (): void {
    foreach (array_keys(app_modules()) as $name) {
        $client = TestClient::forModule($name, test_config());

        // The platform is there: sign-in and tokens work without other modules.
        $client->get('/login/whoami')->assertStatus(401);
        $client->actingAs(new Identity('alice'))->get('/org/me')->assertOk();

        // The other app modules are not.
        // (A module's submodules are served together, so compare modules.)
        foreach (ModuleMap::names(app_modules()) as $other) {
            if ($other !== ModuleMap::moduleOf($name)) {
                $client->get('/' . $other)->assertStatus(404);
            }
        }
    }
});

test('a standalone module serves the same URLs as in the central API', function (): void {
    $client = TestClient::forModule('users', test_config());
    $client->app()->container->get(UsersRepository::class)->add('alice');

    $client->actingAs(new Identity('alice'))->get('/users/me')->assertOk()->assertJsonContains(['username' => 'alice']);
});

/**
 * The fully qualified class names a PHP file refers to in code (not in
 * comments), resolved against its `use` statements.
 *
 * @return list<string>
 */
function referenced_module_namespaces(string $file): array
{
    $found = [];
    foreach (token_get_all((string) file_get_contents($file)) as $token) {
        if (is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && preg_match('/^\\\\?bapersbw\\\\Modules\\\\([A-Za-z0-9_]+)/', $token[1], $m) === 1
        ) {
            $found[] = $m[1];
        }
    }

    return array_values(array_unique($found));
}

/** @return list<string> */
function php_files(string $dir): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

test('no module uses another module\'s code', function (): void {
    $violations = [];
    foreach (glob(dirname(__DIR__) . '/src/Modules/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $own = basename($dir);
        foreach (php_files($dir) as $file) {
            foreach (referenced_module_namespaces($file) as $module) {
                if ($module !== $own) {
                    $violations[] = substr($file, strlen(dirname(__DIR__)) + 1) . " uses Modules\\{$module}";
                }
            }
        }
    }

    assert_same([], $violations, 'modules may only depend on the framework core (src/ outside Modules/)');
});

test('the framework core uses no module\'s code', function (): void {
    $violations = [];
    foreach (php_files(dirname(__DIR__) . '/src') as $file) {
        if (str_contains(str_replace('\\', '/', $file), '/src/Modules/')) {
            continue;
        }
        foreach (referenced_module_namespaces($file) as $module) {
            $violations[] = substr($file, strlen(dirname(__DIR__)) + 1) . " uses Modules\\{$module}";
        }
    }

    assert_same([], $violations);
});
