<?php

declare(strict_types=1);

use bapersbw\Modules\Login\LoginWebservice;
use bapersbw\Modules\OAuth\OAuthWebservice;
use bapersbw\Modules\Org\OrgWebservice;
use bapersbw\Modules\Users\UsersWebservice;

/**
 * Module map: the first URL segment => the webservice class that owns it.
 *
 * Adding a module is a one-liner here plus a class extending
 * {@see bapersbw\Webservice}. This is the heart of expandability.
 */
return [
    // Platform (PlatformModule): central sign-in, tokens, users' roles.
    // Mounted in every deployment; no scope needed.
    'login' => LoginWebservice::class,
    'oauth' => OAuthWebservice::class,
    'org' => OrgWebservice::class,

    // App modules: one complete API per front-end, each able to run on its
    // own (config modules.enabled picks which ones a deployment serves).
    'users' => UsersWebservice::class,
];
