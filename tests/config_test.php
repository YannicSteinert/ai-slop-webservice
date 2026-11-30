<?php

declare(strict_types=1);

use bapersbw\Config\ConfigCheck;

/** The committed baseline with an overlay merged the way config.php does it. */
function merged_config(array $overlay): array
{
    $merge = static function (array $base, array $over) use (&$merge): array {
        foreach ($over as $key => $value) {
            $base[$key] = is_string($key) && is_array($base[$key] ?? null) && is_array($value) && !array_is_list($value)
                ? $merge($base[$key], $value)
                : $value;
        }

        return $base;
    };

    // tests/run.php makes config.php skip this machine's config.local.php.
    $baseline = require dirname(__DIR__) . '/config/config.php';

    return $merge($baseline, $overlay);
}

function errors_of(array $config): array
{
    return array_values(array_map(
        static fn ($i) => $i['message'],
        array_filter(ConfigCheck::run($config), static fn ($i) => $i['level'] === 'error'),
    ));
}

test('the production example passes config:check without errors', function (): void {
    $config = merged_config(require dirname(__DIR__) . '/config/config.local.php.production-example');

    assert_same([], errors_of($config));
});

test('the developer example is flagged as not production-ready', function (): void {
    $errors = errors_of(merged_config(require dirname(__DIR__) . '/config/config.local.php.example'));

    foreach (['debug is on', 'auth.ldap.fake is on', 'database.driver is sqlite', "roles.source is not 'org_tree'", 'openapi.serve is on'] as $expected) {
        assert_true(count(array_filter($errors, static fn ($e) => str_starts_with($e, $expected))) === 1, "expected: {$expected}");
    }
});

test('a wildcard or plain-HTTP CORS origin is an error', function (): void {
    $errors = errors_of(merged_config([
        'cors' => ['allowed_origins' => ['*', 'http://app.example.gov']],
    ] + require dirname(__DIR__) . '/config/config.local.php.production-example'));

    assert_true(in_array("cors.allowed_origins contains '*': list each front-end origin.", $errors, true));
    assert_true(in_array('cors origin http://app.example.gov is plain HTTP.', $errors, true));
});
