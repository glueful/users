<?php

declare(strict_types=1);

namespace Glueful\Extensions\Users\Tests\Feature;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Users\UsersServiceProvider;
use Glueful\Routing\Router;
use Glueful\Routing\RouteSwitches;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The 2FA, user-lookup and user-list routes are framework route switches, not `if (config(...))`
 * checks around loadRoutesFrom(): each value is part of the cached route table's signature, so
 * turning one off in `.env` removes its routes instead of leaving them live under the route cache.
 */
final class UsersRouteSwitchTest extends TestCase
{
    private const GATED_FILES = ['/routes/2fa.php', '/routes/user-lookup.php', '/routes/user-list.php'];

    public function testEveryGatedRouteIsOffByDefault(): void
    {
        [$routes, $context] = $this->load([]);

        self::assertSame([], $routes);
        $inputs = $context->routeSignatureInputs();
        foreach (array_keys(UsersServiceProvider::ROUTE_SWITCHES) as $key) {
            self::assertSame('0', $inputs[RouteSwitches::SIGNATURE_PREFIX . $key] ?? null, $key);
        }
    }

    public function testTwoFactorRoutesFollowTheirSwitch(): void
    {
        [$routes, $context] = $this->load(['auth.two_factor.enabled' => true]);

        self::assertSame(['POST /2fa/disable', 'POST /2fa/enable', 'POST /2fa/verify'], $routes);
        self::assertSame(
            '1',
            $context->routeSignatureInputs()[RouteSwitches::SIGNATURE_PREFIX . 'auth.two_factor.enabled'] ?? null
        );
    }

    public function testLookupWithoutListRegistersOnlyTheLookup(): void
    {
        [$routes] = $this->load(['users.user_lookup.enabled' => true]);

        self::assertSame(['GET /users/{uuid}'], $routes);
    }

    public function testListNeedsBothSwitches(): void
    {
        [$listOnly] = $this->load(['users.user_lookup.list.enabled' => true]);
        [$both] = $this->load(['users.user_lookup.enabled' => true, 'users.user_lookup.list.enabled' => true]);

        self::assertSame([], $listOnly);
        self::assertSame(['GET /users', 'GET /users/{uuid}'], $both);
    }

    public function testTheProviderDeclaresTheSwitchesWithTheConfigDefaults(): void
    {
        $users = require __DIR__ . '/../../config/users.php';
        $auth = require __DIR__ . '/../../vendor/glueful/framework/config/auth.php';

        self::assertSame(
            [
                'auth.two_factor.enabled' => (bool) $auth['two_factor']['enabled'],
                'users.user_lookup.enabled' => (bool) $users['user_lookup']['enabled'],
                'users.user_lookup.list.enabled' => (bool) $users['user_lookup']['list']['enabled'],
            ],
            UsersServiceProvider::ROUTE_SWITCHES
        );
    }

    /**
     * @param array<string, bool> $overrides
     * @return array{0: list<string>, 1: ApplicationContext} sorted "METHOD /path" routes
     */
    private function load(array $overrides): array
    {
        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        foreach ($overrides as $key => $value) {
            $context->overrideConfig($key, $value);
        }
        $switches = RouteSwitches::forContext($context);
        foreach (UsersServiceProvider::ROUTE_SWITCHES as $key => $default) {
            $switches->declare($key, $default);
        }
        // Only the route switches: no ApplicationContext binding keeps the route cache off.
        $container = new class ($switches) implements ContainerInterface {
            public function __construct(private RouteSwitches $switches)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === RouteSwitches::class) {
                    return $this->switches;
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === RouteSwitches::class;
            }
        };

        $router = new Router($container);
        foreach (self::GATED_FILES as $file) {
            (static function (Router $router, string $path): void {
                require $path;
            })($router, dirname(__DIR__, 2) . $file);
        }

        $routes = array_map(
            static fn (array $route): string => $route['method'] . ' ' . $route['path'],
            $router->getAllRoutes()
        );
        sort($routes);

        return [$routes, $context];
    }
}
