# Routing Errors

`RoutingMiddleware` throws an exception for a request it cannot route:

| Exception | Status | Thrown when | Headers |
|-----------|--------|-------------|---------|
| `RouteNotFoundException` | `404` | No route matches the path | — |
| `MethodNotAllowedException` | `405` | The path exists for other methods only | `Allow` |
| `InvalidRouteParameterException` | `400` | A route parameter decodes to a control character, such as `%00` or `%0A` | — |

`RouteDispatcher` also throws `RouteNotFoundException` for a request that reaches it without a handler, for example when no routing middleware is listed.

All three are in `Solo\Application\Exception` and extend `RoutingException`, a `RuntimeException`. It carries:

- the status: `getStatusCode()`, also the exception code;
- the headers the response must carry: `getHeaders()`, such as `['Allow' => ['GET', 'HEAD']]`;
- `applyTo($response)`, which puts both on a response and keeps its body and other headers.

`MethodNotAllowedException::getAllowedMethods()` lists the allowed methods. Messages name the request, such as `No route matches GET /missing`. They escape control characters and backslashes in the method and path so that a literal `\n` stays distinct from a line break.

There are three ways to turn these exceptions into responses.

## Empty responses

List `RoutingErrorMiddleware` right before `RoutingMiddleware`. It answers a `RoutingException` with an empty response of that status and those headers:

```php
<?php

use Solo\Application\RoutingErrorMiddleware;
use Solo\Application\RoutingMiddleware;

return [
    CorsMiddleware::class,
    AccessLogMiddleware::class,
    ErrorHandlerMiddleware::class,
    RoutingErrorMiddleware::class,
    RoutingMiddleware::class,
];
```

The middleware in front of it see that response like any other: `CorsMiddleware` adds its headers to a `404` and `AccessLogMiddleware` logs it.

## Rendering errors yourself

To answer them in your own format, catch `RoutingException` in your error middleware and leave `RoutingErrorMiddleware` out, or it would catch them first:

```php
<?php

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Solo\Application\Exception\RoutingException;
use Solo\Application\RoutingErrorHandlerInterface;

final class ErrorHandlerMiddleware implements RoutingErrorHandlerInterface
{
    public function __construct(private readonly ResponseFactoryInterface $responses)
    {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (RoutingException $e) {
            $response = $this->responses->createResponse()->withHeader('Content-Type', 'application/json');
            $response->getBody()->write(json_encode(['error' => $e->getStatusCode()], JSON_THROW_ON_ERROR));

            return $e->applyTo($response);
        }
    }
}
```

```php
<?php

use Solo\Application\RoutingMiddleware;

return [
    CorsMiddleware::class,
    ErrorHandlerMiddleware::class,
    RoutingMiddleware::class,
];
```

`applyTo()` sets the status and adds `Allow` to a `405`, so the response stays correct whatever body you write.

### Catch-all error handlers

An error middleware that catches every `Throwable` sees routing exceptions too, unless `RoutingErrorMiddleware` is listed after it. Catch `RoutingException` first, or a `404` becomes a `500`:

```php
try {
    return $handler->handle($request);
} catch (RoutingException $e) {
    return $e->applyTo($this->responses->createResponse());
} catch (Throwable $e) {
    $this->logger->error($e->getMessage(), ['exception' => $e]);

    return $this->responses->createResponse(500);
}
```

A handler that takes the status from `getCode()` gets it right, but has to add `getHeaders()` as well, or a `405` goes out without `Allow`.

## The fallback

`Application::handle()` wraps the whole pipeline in the `RoutingErrorHandlerInterface` from the container. By default that entry resolves to `RoutingErrorMiddleware`. Any `RoutingException` that escapes the pipeline becomes an empty response with the right status and headers.

To customize this response, register the [JSON middleware above](#rendering-errors-yourself) as `RoutingErrorHandlerInterface` in a provider, or after the constructor. This interface extends PSR-15 `MiddlewareInterface` and works with Solo Container 4.

```php
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Solo\Application\RoutingErrorHandlerInterface;

$container->set(
    RoutingErrorHandlerInterface::class,
    static fn(ContainerInterface $c) => new ErrorHandlerMiddleware($c->get(ResponseFactoryInterface::class)),
);
```

This binding replaces the default fallback. A `RoutingErrorMiddleware::class` entry in the middleware list still catches exceptions first. Omit that entry to let the fallback render them.

The fallback runs outside the pipeline. If CORS, security headers or access logs need to see these responses, put the error handler [inside the pipeline](#rendering-errors-yourself) instead.

## Your own routing exceptions

`RoutingException` is abstract, with a public constructor: `(string $message, int $statusCode, array $headers = [], ?Throwable $previous = null)`. Extend it for a request your own code cannot route, and `RoutingErrorMiddleware` or your error middleware answer it like the built-in ones:

```php
<?php

use Solo\Application\Exception\RoutingException;

final class GoneException extends RoutingException
{
    public function __construct(string $path)
    {
        parent::__construct(self::printable($path) . ' is gone', 410);
    }
}
```

`RoutingErrorMiddleware` catches it wherever it is thrown inside it: in `RoutingMiddleware`, in route middleware or in a handler.

See the [exceptions reference](/api/exceptions).
