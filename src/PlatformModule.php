<?php

declare(strict_types=1);

namespace bapersbw;

/**
 * Marks a module as part of the central platform: authentication (Login,
 * OAuth) and who-may-do-what (Org). Every deployment mounts all platform
 * modules, whichever app modules it serves, because the framework core needs
 * their tables (tokens, throttling, roles).
 *
 * Platform routes need no module scope: any front-end may sign in, refresh
 * tokens and ask for the current user's roles. Everything else is an app
 * module: one complete API for one front-end, standing on its own.
 *
 * @see ModuleMap
 */
interface PlatformModule
{
}
