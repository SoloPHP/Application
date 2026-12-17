# Service Providers

Providers fill the container during bootstrap. A provider is a plain class with a public `register()` method that receives the container; there is no interface to implement:

```php
<?php

namespace App\Providers;

use PDO;
use Psr\Container\ContainerInterface;
use Solo\Application\Config;
use Solo\Contracts\Container\WritableContainerInterface;

final class DatabaseServiceProvider
{
    public function register(WritableContainerInterface $container): void
    {
        $container->set(PDO::class, function (ContainerInterface $c) {
            $path = $c->get(Config::class)->basePath . '/var/app.sqlite';

            return new PDO('sqlite:' . $path);
        });
    }
}
```

List the providers in `Config::$providers`, usually through `app/providers.php`:

```php
<?php

use App\Providers\DatabaseServiceProvider;
use App\Providers\HttpServiceProvider;

return [
    HttpServiceProvider::class,
    DatabaseServiceProvider::class,
];
```

- Each provider is instantiated once, with `new` and no arguments, so its constructor cannot take dependencies. A class without a public `register()` method makes the constructor throw `InvalidArgumentException`.
- Providers run in list order, after `Application` has registered its [own services](/guide/lifecycle#container-services) and before the routes are loaded.
- `set()` registers a factory. The factory receives the container and runs when the service is first resolved, usually while a request is handled, not during bootstrap.

## HTTP services

Every application registers a PSR-17 response factory, the incoming request and an emitter. The [quick start](/guide/quick-start#service-provider) shows a provider for `nyholm/psr7` and `solophp/http-emitter`:

| Service ID | Used by |
|------------|---------|
| `Psr\Http\Message\ResponseFactoryInterface` | `RouteDispatcher` and `RoutingErrorMiddleware`, on every request |
| `Psr\Http\Message\ServerRequestInterface` | `run()` called without a request |
| `Solo\Contracts\Http\EmitterInterface` | `run()` |

An application that only calls `handle()`, such as a worker or a test, needs the response factory alone.

## Replacing services

With `solophp/container`, `set()` replaces an earlier factory for the same ID, so a later provider can override an earlier one. In version 4, a factory registered under a class or interface name must return an instance of that type. To customize routing errors, [catch them in your own middleware](/features/routing-errors#rendering-errors-yourself) or [register a fallback](/features/routing-errors#the-fallback) under `Solo\Application\RoutingErrorHandlerInterface`.

`Application` replaces any provider binding for `Solo\Router\Router` with the built router after loading the routes.

## Services that need the router

During provider and route registration the built-in `Router` and `RoutingMiddleware` factories throw `LogicException`. This also applies when the container tries to autowire a service such as `UrlGenerator` that needs the router. Defer the lookup until after bootstrap by registering a factory.

For example, [Solo Router](https://solophp.github.io/Router/features/url-generation) provides a URL generator that takes the built router.

```php
<?php

namespace App\Providers;

use Psr\Container\ContainerInterface;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Router\Router;
use Solo\Router\UrlGenerator;

final class RoutingServiceProvider
{
    public function register(WritableContainerInterface $container): void
    {
        // Runs on first use, when the router is registered
        $container->set(UrlGenerator::class, fn(ContainerInterface $c) => new UrlGenerator($c->get(Router::class)));
    }
}
```

For a route `/users/{id}` named `users.show`, `$urls->generate('users.show', ['id' => 42])` returns `/users/42`. With `solophp/container`, you can also let the container autowire `UrlGenerator` and omit this provider.

## Reading configuration

`Config` is in the container, so factories can read `basePath`, as `DatabaseServiceProvider` above does. Values that differ per environment, such as credentials, are usually read in the factory, for example with `getenv()`, so they are looked up only when the service is used.
