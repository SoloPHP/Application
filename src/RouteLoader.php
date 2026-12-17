<?php

declare(strict_types=1);

namespace Solo\Application;

use RuntimeException;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Router\RouteCache;
use Solo\Router\RouteCollector;
use Solo\Router\Router;
use UnexpectedValueException;

/** @internal */
final readonly class RouteLoader
{
    public function __construct(
        private Config $config,
        private WritableContainerInterface $container,
    ) {
    }

    public function load(): Router
    {
        $cachePath = $this->config->routesCachePath;
        if ($cachePath !== null) {
            return (new RouteCache($cachePath))->load($this->register(...));
        }

        $routes = new RouteCollector();
        $this->register($routes);

        return $routes->build();
    }

    private function register(RouteCollector $routes): void
    {
        $path = $this->config->routesPath;
        $file = stream_resolve_include_path($path);
        if ($file === false || !is_file($file)) {
            throw new RuntimeException("Routes file not found: $path");
        }

        // Keep $this out of the routes file.
        $register = (static fn(): mixed => require $file)();
        if (!is_callable($register)) {
            throw new UnexpectedValueException(sprintf(
                'Routes file %s must return a callable, %s returned',
                $path,
                get_debug_type($register)
            ));
        }

        $register($routes, $this->container);
    }
}
