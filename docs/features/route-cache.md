# Route Cache

Without a cache, every boot registers the routes and compiles their patterns into the router — under PHP-FPM, on every request. Set `routesCachePath` to keep the built router in a PHP file instead:

```php
<?php

use Solo\Application\Application;
use Solo\Application\Config;

$app = new Application(new Config(
    basePath: $basePath,
    routesPath: $basePath . '/app/routes.php',
    providers: require $basePath . '/app/providers.php',
    middleware: require $basePath . '/app/middleware.php',
    routesCachePath: $basePath . '/var/cache/routes.php',
));
```

The first boot runs `routes.php`, builds the router and writes the file, creating its directory if needed. On a cache hit, the application skips `routes.php` entirely. In the [Solo Router benchmarks](https://solophp.github.io/Router/guide/performance#building), loading a warm cache and resolving one request took about 2 µs. Building 1,000 routes and resolving the same request took 1.3–3.1 ms.

## Rules

- Use a dedicated path outside the web root and source tree, in a directory only the application can write. PHP executes this file. On the first load in a request, a script already compiled by OPcache can run without a header check.
- Solo Router checks the header before replacing or deleting a file and before including a file that OPcache does not hold yet. An unrecognized header raises `Solo\Router\UnsafeRouteCacheException`, a `RuntimeException`, and leaves the file in place. A missing or empty file can be populated on a cache miss.
- If the worker cannot read the file, each boot builds the router in memory and leaves the file alone. Warm the cache as the PHP worker user or grant that user read access.
- The file is not compared with `routes.php`: delete it whenever the routes change, for example in your deploy script, and leave `routesCachePath` unset during development.
- Use strings, numbers, booleans, `null`, arrays and enums for handlers, middleware and attributes. When writing the cache, a closure or an object other than an enum causes a `LogicException` naming the route.
- Use an absolute path. The CLI and PHP-FPM can have different working directories.
- Keep `routes.php` to route definitions. A cache hit skips this file entirely.

```php
<?php

use Solo\Router\RouteCollector;

return function (RouteCollector $r): void {
    $r->get('/users/{id}', [UserController::class, 'show']);         // Cacheable
    $r->get('/health', HealthCheck::class)->middleware('auth');      // Cacheable
    $r->get('/ping', fn($request, $response) => $response);          // LogicException
    $r->get('/admin', AdminController::class)
        ->attribute('policy', new AdminPolicy());                     // LogicException
};
```

If the file cannot be written, the constructor throws `RuntimeException`.

## Clearing the cache

Delete the cache file when you deploy new routes. For the example path above, run this from the application root.

```bash
rm -f var/cache/routes.php
```

The next request builds the router and writes the file again. If the worker can call `opcache_invalidate()`, Solo Router also invalidates the compiled file in that worker's OPcache.

**When `opcache.validate_timestamps=0` and the worker cannot invalidate the file** (for example, because of `opcache.restrict_api`), reload PHP-FPM during deployment. Otherwise the first request can build the new routes and the next request can serve the old ones from OPcache.

From PHP, `RouteCache::clear()` checks the file before deleting it and requests invalidation when the OPcache API is available. It refuses to delete an unreadable or unrecognized file.

```php
<?php

use Solo\Router\RouteCache;

(new RouteCache('/var/www/app/var/cache/routes.php'))->clear();
```

## Writing the cache on deploy

To build the router before the first request, run a deploy script with the [same configuration as the front controller](/guide/configuration#sharing-the-configuration). The script exits without changing the cache when caching is disabled.

```php
<?php
// bin/warm-route-cache.php

use Solo\Application\Application;
use Solo\Router\RouteCache;

require __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../app/config.php';

if ($config->routesCachePath === null) {
    exit(0);
}

(new RouteCache($config->routesCachePath))->clear();
new Application($config); // runs routes.php and writes the cache file
```

The example configuration enables caching in production. Run the script from the application root.

```bash
APP_ENV=production php bin/warm-route-cache.php
```

- The CLI cannot invalidate PHP-FPM's OPcache. With `opcache.validate_timestamps=0`, reload PHP-FPM after writing the file, as you do after a code change, or PHP-FPM keeps serving the old routes.
- The file must be readable by the PHP-FPM user.
- OPcache does not store a file modified less than `opcache.file_update_protection` seconds ago, 2 by default: see [concurrency and OPcache](https://solophp.github.io/Router/features/caching#concurrency-and-opcache) in the Solo Router documentation.

## OPcache

Enable OPcache in production. Without it, PHP parses the cache file on every request, which is still faster than building the router but much slower than loading it from OPcache.

See the [Solo Router cache guide](https://solophp.github.io/Router/features/caching) for the file format, atomic writes and storing the router elsewhere.
