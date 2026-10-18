<?php

declare(strict_types=1);

use bapersbw\Application;
use bapersbw\Http\Request;
use bapersbw\ModuleMap;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/config.php';
$modules = ModuleMap::load($config); // platform + this deployment's app modules

$app = new Application($config, $modules);

// Policies are registered by the modules that own them (ProvidesPolicies),
// not here. See docs/authorization.md.

$app->handle(Request::fromGlobals((string) ($config['base_path'] ?? '')))->send();
