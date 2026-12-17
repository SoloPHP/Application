# Upgrading to 4.1

Solo Application 4.1 requires PHP `^8.3` and [Solo Router](https://solophp.github.io/Router/) `^4.3`. Choose the instructions for your current version. Projects on PHP 8.2 can stay on 3.x.

## From 4.0.1

Keep your existing `Config`, `routes.php` and middleware list. Update the application and allow Composer to update the router in your lock file.

```bash
composer require "solophp/application:^4.1" --with-all-dependencies
```

If your project pins `solophp/router` to a version below 4.3, [update both requirements](#dependencies). Check these points before deploying.

- **Routing errors.** To customize the fallback around the pipeline, bind an implementation of [`RoutingErrorHandlerInterface`](/features/routing-errors#the-fallback) under that interface. This works with Solo Container 4, which checks service types. An explicit `RoutingErrorMiddleware` inside the pipeline still catches routing exceptions first.
- **Providers.** Resolve `Router`, `RoutingMiddleware` and services that depend on them [after bootstrap](/features/service-providers#services-that-need-the-router). A lookup that reaches either built-in factory during provider or route registration throws `LogicException`.
- **Route cache.** Router 4.3 reads 4.2 exports directly and rebuilds earlier 4.x exports. Use a [dedicated cache path](/features/route-cache#rules). An unreadable cache is bypassed. A failed header check raises `Solo\Router\UnsafeRouteCacheException` and leaves the file in place.

## From 4.0.0

Version 4.0.0 already throws routing exceptions, but it takes a Router 3.5 instance from the container through `RouterInterface`. Move to PHP 8.3 or later, update [both dependencies](#dependencies) and follow the [router migration](#router). The first argument of `RoutingMiddleware` changes from `RouterInterface` to `Solo\Router\Router`.

## From 3.x {#from-3-x}

Application 4.1 builds its own router and reports routing failures through exceptions. Follow the dependency and router changes below, then choose how to [handle routing exceptions](#routing-exceptions).

## Dependencies

Update both packages together if you use the router directly. Otherwise you can remove your direct router requirement and let Application install it.

```bash
composer require "solophp/application:^4.1" "solophp/router:^4.3"
```

The router contracts of `solophp/contracts`, `RouterInterface` and `AllowedMethodsInterface`, are no longer used. The container and the emitter still come through `WritableContainerInterface` and `EmitterInterface`.

## Router

### Remove the router bindings

In 3.x a provider registered the router, and `Application` took it from the container:

```php
// 3.x
$container->set(RouterInterface::class, fn() => new RouteCollector());
$container->set(RouteCollector::class, fn(ContainerInterface $c) => $c->get(RouterInterface::class));
```

Delete both bindings. `Application` now creates the `RouteCollector` itself, builds the router and registers it as `Solo\Router\Router` once the providers have run. A `RouteCollector` binding left in a provider would give the services that take it an empty collector.

### Update routes.php

`routes.php` receives a `Solo\Router\RouteCollector`: change callables type-hinted with `RouterInterface`.

```php
<?php

use Psr\Container\ContainerInterface;
use Solo\Router\RouteCollector;

return function (RouteCollector $r, ContainerInterface $container): void {
    $r->get('/users/{id}', [UserController::class, 'show'])->name('users.show');
};
```

Route definitions follow Solo Router 4: for example, duplicate names and paths now throw when the router is built, which happens in the `Application` constructor. See the [router migration guide](https://solophp.github.io/Router/guide/migration-v4).

### Services that use the router

A service that took `RouteCollector` or `RouterInterface` from the container, for example to generate URLs, has to take `Solo\Router\Router` and use `getRouteByName()`:

```php
// 3.x
public function __construct(private RouteCollector $routes) {}

// 4.1
public function __construct(private Router $router) {}
```

Resolve it lazily, in a factory, not inside a provider's `register()`. See [services that need the router](/features/service-providers#services-that-need-the-router).

### `$app->router`

`$app->router` is a `Solo\Router\Router` with `resolve()`, `getRouteByName()`, `getRoutes()` and `getAllowedMethods()`. See the [Router API](https://solophp.github.io/Router/api/router).

### `RoutingMiddleware`

The constructor is `(Router $router, ContainerInterface $container)`: it takes the built router and no longer takes a `ResponseFactoryInterface`. If you created it yourself, take it from the container instead, where `Application` registers it. To route with another router, list your own routing middleware: see [custom routing middleware](/features/routing#custom-routing-middleware).

### New: route cache

`Config::$routesCachePath` keeps the built router in a PHP file, so a request skips registering and compiling routes. See [Route Cache](/features/route-cache).

## Routing exceptions

`RoutingMiddleware` throws `RouteNotFoundException`, `MethodNotAllowedException` or `InvalidRouteParameterException` instead of returning an empty `404`, `405` or `400`. `RouteDispatcher` throws `RouteNotFoundException` instead of returning `404` for a request without a handler. All three extend `Solo\Application\Exception\RoutingException`.

### Keep the empty responses

List `RoutingErrorMiddleware` right before `RoutingMiddleware`. The middleware in front of it see its responses as they saw the responses of `RoutingMiddleware` in 3.x:

```php
<?php

use Solo\Application\RoutingErrorMiddleware;
use Solo\Application\RoutingMiddleware;

return [
    CorsMiddleware::class,
    ErrorHandlerMiddleware::class,
    RoutingErrorMiddleware::class, // new in 4.0
    RoutingMiddleware::class,
];
```

Or catch `RoutingException` in your error middleware to render the errors in your own format: see [routing errors](/features/routing-errors#rendering-errors-yourself).

### What changes if you do neither

- `Application::handle()` answers the exceptions outside every middleware. Middleware that add headers or log on the way out, such as CORS, security headers or an access log, no longer see `404`, `405` and `400` responses.
- An error middleware that catches every `Throwable` now sees these exceptions as well, unless `RoutingErrorMiddleware` is listed after it. Handle `RoutingException` first, or a `404` becomes a `500`. One that takes the status from `getCode()` gets the status right but has to add `getHeaders()`, or a `405` goes out without `Allow`.
- A middleware that customized `404` or `405` by checking the status of the response it got back no longer sees them: catch `RoutingException` instead.

For example, a middleware that rendered a `404` page:

```php
// 3.x
$response = $handler->handle($request);

return $response->getStatusCode() === 404 ? $this->notFoundPage() : $response;
```

```php
// 4.1
try {
    return $handler->handle($request);
} catch (RouteNotFoundException) {
    return $this->notFoundPage();
}
```

A `404` that a controller returns itself is a response, not an exception, and passes through unchanged.

## Checklist

- PHP 8.3 or later
- `solophp/application` `^4.1`; `solophp/router` `^4.3` or removed from your `composer.json`
- No `RouterInterface` or `RouteCollector` bindings in providers
- `routes.php` type-hinted with `RouteCollector` and valid for Solo Router 4
- Services that need the router take `Solo\Router\Router`
- `RoutingErrorMiddleware` listed before `RoutingMiddleware`, or `RoutingException` handled in your error middleware
- Optionally, `routesCachePath` for production
