<?php

/**
 * glueful/users email-PIN 2FA routes — loaded via UsersServiceProvider::register().
 *
 * Registered only while the `auth.two_factor.enabled` route switch is on (TWO_FACTOR_ENABLED,
 * default off); otherwise /2fa/* routes do not exist (404). The switch's value is part of the
 * cached route table's signature, so flipping it rebuilds the table.
 *
 * @var \Glueful\Routing\Router $router
 */

use Glueful\Extensions\Users\Controllers\TwoFactorController;
use Glueful\Routing\Router;

$router->whenEnabled('auth.two_factor.enabled', function (Router $router): void {
    // Email-PIN 2FA: enable, verify, disable
    $router->post('/2fa/enable', [TwoFactorController::class, 'enable'])
        ->rateLimit(3, 1)
        ->middleware(['auth', 'rate_limit'])
        ->name('2fa.enable');

    $router->post('/2fa/verify', [TwoFactorController::class, 'verify'])
        ->rateLimit(5, 1)
        ->middleware('rate_limit')
        ->name('2fa.verify');

    $router->post('/2fa/disable', [TwoFactorController::class, 'disable'])
        ->rateLimit(3, 1)
        ->middleware(['auth', 'rate_limit'])
        ->name('2fa.disable');
});
