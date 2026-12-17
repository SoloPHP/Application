<?php

declare(strict_types=1);

namespace Solo\Application\Tests;

use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Solo\Application\Application;
use Solo\Application\Config;
use Solo\Application\Exception\RoutingException;
use Solo\Application\RoutingErrorHandlerInterface;
use Solo\Application\RoutingErrorMiddleware;
use Solo\Application\RoutingMiddleware;
use Solo\Application\Tests\Fixtures\DelegatingContainer;
use Solo\Application\Tests\Fixtures\FactoryContainer;
use Solo\Application\Tests\Fixtures\FreezingContainer;
use Solo\Application\Tests\Fixtures\HttpServiceProvider;
use Solo\Application\Tests\Fixtures\SpyEmitter;
use Solo\Application\Tests\Fixtures\TraceMiddleware;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Contracts\Http\EmitterInterface;
use Solo\Router\Results\Matched;
use Solo\Router\Router;

/**
 * The whole stack: solophp/container, solophp/router, nyholm/psr7 and the routes in Fixtures/routes.php.
 */
final class ApplicationIntegrationTest extends TestCase
{
    public function testDispatchesControllerWithDecodedParams(): void
    {
        $response = $this->handle('GET', '/users/j%C3%B6rg');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('user jörg', (string) $response->getBody());
    }

    public function testRunsGlobalGroupAndRouteMiddlewareInOrder(): void
    {
        $app = $this->app(middleware: ['trace.global', RoutingMiddleware::class, 'trace.after']);

        $response = $app->handle($this->request('GET', '/admin/reports/daily'));

        $this->assertSame('global>outer>inner>route>after>handler', (string) $response->getBody());
    }

    public function testRouteNameAndAttributesReachHandler(): void
    {
        $response = $this->handle('GET', '/billing/invoices/42');

        $this->assertSame(
            ['name' => 'invoices.show', 'attributes' => ['permission' => 'billing.view', 'plan' => 'pro']],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testClosureRouteMiddleware(): void
    {
        $response = $this->handle('GET', '/closure');

        $this->assertSame('yes', $response->getHeaderLine('X-Closure'));
        $this->assertSame('global>handler', (string) $response->getBody());
    }

    public function testObjectMethodAndCallableStringHandlers(): void
    {
        $this->assertSame('global>handler', (string) $this->handle('GET', '/object')->getBody());
        $this->assertSame('pong', (string) $this->handle('GET', '/static')->getBody());
    }

    public function testAnswers405WithAllowHeader(): void
    {
        $response = $this->handle('POST', '/users/1');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, HEAD', $response->getHeaderLine('Allow'));
        $this->assertSame('', (string) $response->getBody());
    }

    public function testAnswers404ForUnknownPath(): void
    {
        $response = $this->handle('GET', '/missing');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testAnswers400ForParameterDecodingToControlCharacter(): void
    {
        $this->assertSame(400, $this->handle('GET', '/users/a%00b')->getStatusCode());
    }

    public function testErrorMiddlewareAnswersRoutingErrorsInItsOwnFormat(): void
    {
        $errors = function (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
            try {
                return $handler->handle($request);
            } catch (RoutingException $e) {
                $response = (new Psr17Factory())->createResponse();
                $response->getBody()->write('error ' . $e->getStatusCode());

                return $e->applyTo($response);
            }
        };
        $app = $this->app(middleware: [$errors, RoutingMiddleware::class]);

        $notAllowed = $app->handle($this->request('POST', '/users/1'));

        $this->assertSame(405, $notAllowed->getStatusCode());
        $this->assertSame('error 405', (string) $notAllowed->getBody());
        $this->assertSame('GET, HEAD', $notAllowed->getHeaderLine('Allow'));
        $this->assertSame('error 404', (string) $app->handle($this->request('GET', '/missing'))->getBody());
    }

    public function testMiddlewareInFrontOfRoutingErrorMiddlewareSeeItsResponses(): void
    {
        $outer = fn(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            => $handler->handle($request)->withHeader('X-Outer', 'yes');
        $app = $this->app(middleware: [$outer, RoutingErrorMiddleware::class, RoutingMiddleware::class]);

        $notFound = $app->handle($this->request('GET', '/missing'));
        $notAllowed = $app->handle($this->request('POST', '/users/1'));

        $this->assertSame([404, 'yes'], [$notFound->getStatusCode(), $notFound->getHeaderLine('X-Outer')]);
        $this->assertSame(
            [405, 'yes', 'GET, HEAD'],
            [$notAllowed->getStatusCode(), $notAllowed->getHeaderLine('X-Outer'), $notAllowed->getHeaderLine('Allow')],
        );
    }

    public function testAnswers404WhenNoMiddlewareRoutesTheRequest(): void
    {
        $response = $this->app(middleware: ['trace.global'])->handle($this->request('GET', '/users/1'));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testFallbackUsesTheRoutingErrorMiddlewareFromTheContainer(): void
    {
        // This container allows a different middleware under a class ID. Solo Container 4 checks the type.
        $app = $this->app(new FactoryContainer());
        $app->container->set(RoutingErrorMiddleware::class, fn() => new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                try {
                    return $handler->handle($request);
                } catch (RoutingException $e) {
                    $response = (new Psr17Factory())->createResponse();
                    $response->getBody()->write('custom ' . $e->getStatusCode());

                    return $e->applyTo($response);
                }
            }
        });

        $this->assertSame('custom 404', (string) $app->handle($this->request('GET', '/missing'))->getBody());
    }

    public function testTypedFallbackHandlesOnlyErrorsThatEscapeThePipeline(): void
    {
        $fallback = new class implements RoutingErrorHandlerInterface {
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                try {
                    return $handler->handle($request);
                } catch (RoutingException $e) {
                    return $e->applyTo((new Psr17Factory())->createResponse())->withHeader('X-Fallback', 'yes');
                }
            }
        };

        $app = $this->app();
        $app->container->set(RoutingErrorHandlerInterface::class, static fn() => $fallback);
        $response = $app->handle($this->request('POST', '/users/1'));
        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, HEAD', $response->getHeaderLine('Allow'));
        $this->assertSame('yes', $response->getHeaderLine('X-Fallback'));

        $app = $this->app(middleware: [RoutingErrorMiddleware::class, RoutingMiddleware::class]);
        $app->container->set(RoutingErrorHandlerInterface::class, static fn() => $fallback);
        $response = $app->handle($this->request('GET', '/missing'));
        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('X-Fallback'));
    }

    public function testHeadIsAnsweredByGetRoute(): void
    {
        $this->assertSame(200, $this->handle('HEAD', '/users/1')->getStatusCode());
    }

    public function testRunEmitsResponse(): void
    {
        $app = $this->app();
        $app->run($this->request('GET', '/users/1'));

        $emitter = $app->container->get(EmitterInterface::class);
        $this->assertInstanceOf(SpyEmitter::class, $emitter);
        $this->assertSame('user 1', (string) $emitter->emitted?->getBody());
    }

    public function testRouterHoldingTheRoutesIsShared(): void
    {
        $app = $this->app();

        $this->assertInstanceOf(Matched::class, $app->router->resolve('GET', '/users/1'));
        $this->assertSame($app->router, $app->container->get(Router::class));
    }

    public function testServesRequestsFromTheRouteCache(): void
    {
        $cache = sys_get_temp_dir() . '/routes_cache_' . uniqid() . '.php';

        try {
            $this->app(routesPath: __DIR__ . '/Fixtures/cacheable-routes.php', routesCachePath: $cache);
            // Boots from the file written above: the routes file is not even looked up
            $app = $this->app(
                middleware: ['trace.global', RoutingMiddleware::class, 'trace.after'],
                routesPath: '/nonexistent/routes.php',
                routesCachePath: $cache,
            );

            $user = $app->handle($this->request('GET', '/users/j%C3%B6rg'));
            $report = $app->handle($this->request('GET', '/admin/reports/daily'));
            $invoice = $app->handle($this->request('GET', '/billing/invoices/42'));
            $notAllowed = $app->handle($this->request('POST', '/users/1'));
        } finally {
            @unlink($cache);
        }

        $this->assertSame('user jörg', (string) $user->getBody());
        $this->assertSame('global>outer>inner>route>after>handler', (string) $report->getBody());
        $this->assertSame(
            ['name' => 'invoices.show', 'attributes' => ['permission' => 'billing.view', 'plan' => 'pro']],
            json_decode((string) $invoice->getBody(), true),
        );
        $this->assertSame([405, 'GET, HEAD'], [$notAllowed->getStatusCode(), $notAllowed->getHeaderLine('Allow')]);
    }

    public function testRouteCacheRejectsRoutesItCannotExport(): void
    {
        $cache = sys_get_temp_dir() . '/routes_cache_' . uniqid() . '.php';

        try {
            $this->app(routesCachePath: $cache);
            $this->fail('Routes with closures and objects were cached');
        } catch (LogicException $e) {
            $this->assertSame(
                "Route 'GET /closure' cannot be exported: its middleware contains Closure; "
                    . 'only scalars, null, arrays and enums can be exported',
                $e->getMessage(),
            );
        }

        $this->assertFileDoesNotExist($cache);
    }

    public function testRoutesSurviveContainerWithoutSharedInstances(): void
    {
        $app = $this->app(new FactoryContainer());

        $response = $app->handle($this->request('GET', '/users/1'));

        $this->assertSame('user 1', (string) $response->getBody());
    }

    public function testBootsWithContainerThatFreezesResolvedServices(): void
    {
        $app = $this->app(new FreezingContainer());

        $this->assertSame('user 1', (string) $app->handle($this->request('GET', '/users/1'))->getBody());
    }

    public function testRouteMiddlewareResolvesThroughTheApplicationContainer(): void
    {
        // Factories receive the inner container, which does not know "trace.fallback"
        $app = $this->app(new DelegatingContainer(['trace.fallback' => new TraceMiddleware('fallback')]));

        $response = $app->handle($this->request('GET', '/fallback'));

        $this->assertSame('global>fallback>handler', (string) $response->getBody());
    }

    private function handle(string $method, string $uri): ResponseInterface
    {
        return $this->app()->handle($this->request($method, $uri));
    }

    private function request(string $method, string $uri): ServerRequestInterface
    {
        return (new Psr17Factory())->createServerRequest($method, $uri);
    }

    /**
     * @param array<callable|string> $middleware
     */
    private function app(
        ?WritableContainerInterface $container = null,
        array $middleware = ['trace.global', RoutingMiddleware::class],
        string $routesPath = __DIR__ . '/Fixtures/routes.php',
        ?string $routesCachePath = null,
    ): Application {
        return new Application(
            new Config(
                basePath: dirname(__DIR__),
                routesPath: $routesPath,
                providers: [HttpServiceProvider::class],
                middleware: $middleware,
                routesCachePath: $routesCachePath,
            ),
            $container,
        );
    }
}
