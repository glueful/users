<?php

/**
 * glueful/users user-lookup route — GET /users/{uuid}.
 *
 * Registered only while the `users.user_lookup.enabled` route switch is on
 * (USERS_USER_LOOKUP_ENABLED, default off); otherwise /users/{uuid} does not exist (404). The
 * switch's value is part of the cached route table's signature, so turning it off in `.env`
 * removes the route instead of leaving it live under the route cache.
 *
 * @var \Glueful\Routing\Router $router
 */

use Glueful\Extensions\Users\Controllers\UserController;
use Glueful\Routing\Router;

$router->whenEnabled('users.user_lookup.enabled', function (Router $router): void {
    $router->get('/users/{uuid}', [UserController::class, 'show'])
        ->middleware(['auth', 'gate_permissions'])
        ->where('uuid', '[A-Za-z0-9_-]+')
        ->name('users.show');
});
