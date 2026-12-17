# Changelog

## 4.1.0 - 2026-12-17

### Routing errors

- Register a `Solo\Application\RoutingErrorHandlerInterface` implementation to handle routing exceptions that escape the middleware pipeline. The default binding resolves to `RoutingErrorMiddleware`. The new interface works with Solo Container 4's service type checks.
- Built-in routing exceptions escape control characters and backslashes in the request method and path so each message stays on one log line.

### Bootstrap and route cache

- Application now requires `solophp/router` `^4.3`. It can load existing Router 4.2 caches. Earlier 4.x exports are rebuilt automatically.
- A failed cache header check raises `Solo\Router\UnsafeRouteCacheException` and leaves the file in place. If the worker cannot read the cache, Application builds the router in memory on each boot.
- Resolving the built-in `Router` or `RoutingMiddleware` during provider or route registration now throws a `LogicException` explaining the boot order.
- Routes without middleware skip the extra route middleware pipeline.

See the [upgrade guide](https://solophp.github.io/Application/guide/upgrading) and [route cache deployment instructions](https://solophp.github.io/Application/features/route-cache#clearing-the-cache).
