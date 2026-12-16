<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Illuminate\Routing\Router;

/**
 * Registers ONE route file the way its stack dictates. Shared by the
 * manager (application router) and routify:doctor (isolated router).
 */
final class StackRouteRegistrar
{
    /**
     * @return bool true when the router was touched (http context)
     */
    public static function register(Router $router, StackConfig $stack, string $file): bool
    {
        if ($stack->context !== StackConfig::CONTEXT_HTTP) {
            require_once $file;

            return false;
        }

        $group = $router;

        if ($stack->middleware !== []) {
            $group = $group->middleware($stack->middleware);
        }
        if ($stack->prefix !== null) {
            $group = $group->prefix($stack->prefix);
        }
        if ($stack->namePrefix !== null) {
            $group = $group->name($stack->namePrefix);
        }
        if ($stack->domain !== null) {
            $group = $group->domain($stack->domain);
        }

        // A stack without any attribute leaves $group as the Router itself,
        // whose group() takes the attributes first.
        if ($group instanceof Router) {
            $group->group([], $file);
        } else {
            $group->group($file);
        }

        return true;
    }
}
