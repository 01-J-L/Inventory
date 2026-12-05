<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Config;
use App\Core\Route;
use Tests\TestCase;

/**
 * Guards the route table itself, so a page added in a later phase cannot
 * forget its permission check. Every route in routes/web.php must be:
 *   - public            (listed in permissions.public_routes; no 'auth')
 *   - guest-only        (permissions.guest_routes; has 'guest')
 *   - any signed-in user (permissions.signed_in_routes; has 'auth')
 *   - or a module page: 'auth' first, then 'permission:<known code>'.
 */
final class RouteGuardTest extends TestCase
{
    /** @return list<Route> */
    private function routes(): array
    {
        App::setRouter(null);
        return App::router()->routes();
    }

    public function testEveryRouteIsNamedAndClassified(): void
    {
        $public = Config::get('permissions.public_routes');
        $guest = Config::get('permissions.guest_routes');
        $signedIn = Config::get('permissions.signed_in_routes');
        $known = array_keys(Config::get('permissions.permissions'));
        $problems = [];

        foreach ($this->routes() as $route) {
            $name = $route->getName();
            $label = implode('|', $route->methods()) . ' ' . $route->path();
            if ($name === null) {
                $problems[] = "{$label}: has no name";
                continue;
            }
            $mw = $route->getMiddleware();
            $permissionMw = array_values(array_filter($mw, static fn ($m) => str_starts_with($m, 'permission:')));

            if (in_array($name, $public, true)) {
                if (in_array('auth', $mw, true) || $permissionMw !== []) {
                    $problems[] = "{$name}: listed as public but has auth/permission middleware";
                }
                continue;
            }
            if (in_array($name, $guest, true)) {
                if (!in_array('guest', $mw, true)) {
                    $problems[] = "{$name}: guest route without 'guest' middleware";
                }
                continue;
            }
            if (!in_array('auth', $mw, true)) {
                $problems[] = "{$name}: not public or guest, but has no 'auth' middleware";
                continue;
            }
            if (in_array($name, $signedIn, true)) {
                continue;
            }
            $roleRoutes = (array) Config::get('permissions.role_routes', []);
            if (isset($roleRoutes[$name])) {
                $want = 'role:' . $roleRoutes[$name];
                if (!in_array($want, $mw, true)) {
                    $problems[] = "{$name}: one-role page without '{$want}'";
                } elseif (array_search('auth', $mw, true) > array_search($want, $mw, true)) {
                    $problems[] = "{$name}: 'role' runs before 'auth'";
                }
                continue;
            }
            if ($permissionMw === []) {
                $problems[] = "{$name}: module route without a 'permission:' check";
                continue;
            }
            if (array_search('auth', $mw, true) > array_search($permissionMw[0], $mw, true)) {
                $problems[] = "{$name}: 'permission' runs before 'auth'";
            }
            foreach ($permissionMw as $m) {
                foreach (explode(',', substr($m, strlen('permission:'))) as $code) {
                    if (!in_array(trim($code), $known, true)) {
                        $problems[] = "{$name}: unknown permission code '{$code}'";
                    }
                }
            }
        }
        $this->assertSame([], $problems);
    }

    public function testPolicyListsOnlyNameRealRoutes(): void
    {
        $names = array_filter(array_map(static fn (Route $r) => $r->getName(), $this->routes()));
        $listed = array_merge(
            Config::get('permissions.public_routes'),
            Config::get('permissions.guest_routes'),
            Config::get('permissions.signed_in_routes')
        );
        $this->assertSame([], array_values(array_diff($listed, $names)), 'stale names in config/permissions.php');
    }

    public function testStateChangingRoutesAreNeverPublic(): void
    {
        $public = Config::get('permissions.public_routes');
        foreach ($this->routes() as $route) {
            if (in_array($route->getName(), $public, true) && array_diff($route->methods(), ['GET', 'HEAD']) !== []) {
                // The only public POST is the reset form, which is protected by its one-time token and CSRF.
                $this->assertSame('password.reset.update', $route->getName(), 'unexpected public POST route');
            }
        }
    }

    /**
     * Phase 6: who may do what with products, suppliers and stock, checked
     * against each role's real permissions from the database.
     */
    public function testCatalogueRoutesFollowTheMatrix(): void
    {
        $db = \Tests\TestDatabase::get();
        \App\Services\PermissionService::useDatabase($db);
        \App\Services\PermissionService::clearCache();
        try {
            $perm = [];
            foreach ($this->routes() as $route) {
                foreach ($route->getMiddleware() as $m) {
                    if (str_starts_with($m, 'permission:')) {
                        // Each permission middleware is one check (any code in it); all checks must pass.
                        $perm[(string) $route->getName()][] = explode(',', substr($m, 11));
                    }
                }
            }
            $may = static function (string $role, string $routeName) use ($perm, $db): bool {
                $codes = \App\Services\PermissionService::forRole((int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]));
                if (in_array('*', $codes, true)) {
                    return true;
                }
                foreach ($perm[$routeName] as $anyOf) {
                    if (array_intersect($anyOf, $codes) === []) {
                        return false;
                    }
                }
                return true;
            };
            $expect = [
                //                          warehouse finance owner  admin
                'products.index'         => [true,  true,  true,  true],
                'products.create'        => [true,  false, true,  true],
                'products.store'         => [true,  false, true,  true],
                'products.show'          => [true,  true,  true,  true],
                'products.edit'          => [true,  false, true,  true],
                'products.update'        => [true,  false, true,  true],
                'products.status'        => [true,  false, true,  true],
                'categories.index'       => [true,  true,  true,  true],
                'categories.store'       => [true,  false, true,  true],
                'categories.edit'        => [true,  false, true,  true],
                'categories.update'      => [true,  false, true,  true],
                'categories.status'      => [true,  false, true,  true],
                'suppliers.index'        => [true,  true,  true,  true],
                'suppliers.create'       => [true,  false, true,  true],
                'suppliers.store'        => [true,  false, true,  true],
                'suppliers.show'         => [true,  true,  true,  true],
                'suppliers.edit'         => [true,  false, true,  true],
                'suppliers.update'       => [true,  false, true,  true],
                'suppliers.status'       => [true,  false, true,  true],
                'inventory.index'        => [true,  true,  true,  true],
                'inventory.movements'    => [true,  true,  true,  true],
                'inventory.adjust'       => [false, false, true,  true],
                'inventory.adjust.store' => [false, false, true,  true],
                'purchases.index'        => [true,  true,  true,  true],
                'purchases.create'       => [true,  false, true,  true],
                'purchases.store'        => [true,  false, true,  true],
                'purchases.show'         => [true,  true,  true,  true],
                'purchases.reverse'      => [true,  false, true,  true],
            ];
            // Inventory reports and audit trail: Finance read-only, Owner and Admin full (export); Warehouse none.
            foreach (['reports.index', 'reports.show', 'audit.index', 'audit.show'] as $name) {
                $expect[$name] = [false, true, true, true];
            }
            $expect['reports.export'] = [false, false, true, true];
            // Excel import: import.run (Warehouse, Owner, Admin); each kind of import is checked again inside.
            foreach (['imports.index', 'imports.create', 'imports.store', 'imports.template', 'imports.show', 'imports.map', 'imports.map.save',
                      'imports.preview', 'imports.confirm', 'imports.cancel'] as $name) {
                $expect[$name] = [true, false, true, true];
            }
            // User Management & System Settings: Owner read-only, Admin full, others none.
            foreach (['users.index', 'users.show', 'permissions.index', 'settings.index'] as $name) {
                $expect[$name] = [false, false, true, true];
            }
            foreach (['users.create', 'users.store', 'users.edit', 'users.update', 'users.status', 'users.unlock', 'users.password',
                      'users.reset_link', 'users.sign_out', 'permissions.update', 'permissions.restore', 'settings.update'] as $name) {
                $expect[$name] = [false, false, false, true];
            }
            $expect['audit.export'] = [false, false, true, true];
            foreach ($expect as $routeName => $allowed) {
                $this->assertTrue(isset($perm[$routeName]), "{$routeName} has a permission");
                foreach (['warehouse', 'finance', 'owner', 'admin'] as $i => $role) {
                    $this->assertSame($allowed[$i], $may($role, $routeName), "{$role} on {$routeName}");
                }
            }
        } finally {
            \App\Services\PermissionService::useDatabase(null);
        }
    }
}
