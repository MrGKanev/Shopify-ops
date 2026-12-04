<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Tests\TestCase;

class WriteRouteAuthorizationTest extends TestCase
{
    /** Signed-in routes any role may post to: read-only lookups and the user's own session. */
    private const OPEN_TO_VIEWERS = ['customers.lookup', 'metafields.lookup', 'metafields.search', 'orders.packing-slip', 'orders.spot-check', 'orders.tag-search', 'orders.tracking', 'logout', 'stores.active'];

    public function test_every_signed_in_write_route_is_gated_or_explicitly_open(): void
    {
        $ungated = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $middleware = $route->gatherMiddleware();
            if (! in_array('auth', $middleware, true) || array_diff($route->methods(), ['GET', 'HEAD']) === [] || ! str_starts_with($route->getActionName(), 'App\\')) {
                continue;
            }
            if (array_filter($middleware, fn (mixed $item): bool => is_string($item) && str_starts_with($item, 'can:')) === []) {
                $ungated[] = (string) $route->getName();
            }
        }

        $this->assertSame([], array_values(array_filter($ungated, fn (string $name): bool => ! $this->isOpen($name))));
    }

    private function isOpen(string $name): bool
    {
        foreach (self::OPEN_TO_VIEWERS as $open) {
            if ($name === $open || $name === $open.'.store' || $name === $open.'.update') {
                return true;
            }
        }

        return false;
    }
}
