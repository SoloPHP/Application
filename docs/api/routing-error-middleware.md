# RoutingErrorMiddleware

`Solo\Application\RoutingErrorMiddleware` answers a [`RoutingException`](/api/exceptions) with an empty response of its status and headers. See [Routing Errors](/features/routing-errors) for usage.

```php
interface RoutingErrorHandlerInterface extends Psr\Http\Server\MiddlewareInterface
final readonly class RoutingErrorMiddleware implements RoutingErrorHandlerInterface
```

List it right before `RoutingMiddleware`, so every middleware in front of it sees and can decorate its responses. `Application` registers it in the container and uses it as the default [fallback](/features/routing-errors#the-fallback) around the whole pipeline. `Application` registers `Solo\Application\RoutingErrorHandlerInterface` to resolve to it; a binding of your own for that interface replaces only the fallback.

## __construct()

```php
public function __construct(ResponseFactoryInterface $responseFactory)
```

`$responseFactory` creates the responses.

## process()

```php
public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
```

Returns the response of `$handler`. If `$handler` throws a `RoutingException`, returns `$exception->applyTo($responseFactory->createResponse())`: an empty response with the exception's status and headers, such as `Allow` for `405`. Other exceptions propagate.
