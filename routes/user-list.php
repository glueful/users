<?php

/**
 * glueful/users user-list route — GET /users (paginated).
 *
 * Registered only while BOTH the `users.user_lookup.enabled` and `users.user_lookup.list.enabled`
 * route switches are on (USERS_USER_LOOKUP_ENABLED + USERS_USER_LIST_ENABLED, both default off):
 * the list is a larger surface than a known-UUID lookup, so it needs its own opt-in on top.
 *
 * @var \Glueful\Routing\Router $router
 */

use Glueful\Extensions\Users\Controllers\UserController;

if (
    $router->routeSwitchEnabled('users.user_lookup.enabled')
    && $router->routeSwitchEnabled('users.user_lookup.list.enabled')
) {
    $router->get('/users', [UserController::class, 'index'])
        ->middleware(['auth', 'gate_permissions'])
        ->name('users.index');
}
