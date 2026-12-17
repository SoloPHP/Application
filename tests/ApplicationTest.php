<?php

declare(strict_types=1);

namespace Solo\Application\Tests;

use ErrorException;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use RuntimeException;
use Solo\Application\Application;
use Solo\Application\Config;
use Solo\Application\RequestAttribute;
use Solo\Application\RoutingErrorHandlerInterface;
use Solo\Application\RoutingErrorMiddleware;
use Solo\Application\Tests\Fixtures\HttpServiceProvider;
use Solo\Application\Tests\Fixtures\SpyEmitter;
use Solo\Container\Container;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Contracts\Http\EmitterInterface;
use Solo\Router\Results\Matched;
use Solo\Router\Router;
use Solo\Router\UnsafeRouteCacheException;
use UnexpectedValueException;

final class ApplicationTest extends TestCase
{
    /** @var list<string> */
    private array $routesFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->routesFiles as $file) {
            @unlink($file);
        }
    }

    public function testConstructorRegistersConfigAndContainer(): void
    {
        $container = $this->createContainer();
        $config = $this->createConfig();

        $app = new Application($config, $container);

        $this->assertSame($config, $app->config);
        $this->assertSame($container, $app->container);
        $this->assertSame($config, $container->get(Config::class));
        $this->assertSame($container, $container->get(ContainerInterface::class));
        $this->assertSame(
            $container->get(RoutingErrorMiddleware::class),
            $container->get(RoutingErrorHandlerInterface::class),
        );
    }

    public function testConstructorUsesDefaultContainer(): void
    {
        $app = new Application($this->createConfig(providers: [HttpServiceProvider::class]));

        $this->assertInstanceOf(Container::class, $app->container);
    }

    public function testConstructorRegistersProviders(): void
    {
        $app = new Application($this->createConfig(providers: [HttpServiceProvider::class]), new Container());

        $this->assertInstanceOf(SpyEmitter::class, $app->container->get(EmitterInterface::class));
    }

    public function testConstructorRejectsProviderWithoutRegisterMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Service provider stdClass must have a public register() method');

        new Application($this->createConfig(providers: [\stdClass::class]), $this->createContainer());
    }

    public function testConstructorRejectsProviderWithNonPublicRegisterMethod(): void
    {
        $provider = new class {
            protected function register(WritableContainerInterface $container): void
            {
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must have a public register() method');

        new Application($this->createConfig(providers: [$provider::class]), $this->createContainer());
    }

    public function testConstructorAcceptsProviderThatRegistersThroughCall(): void
    {
        $provider = new class {
            /**
             * @param array{WritableContainerInterface} $arguments
             */
            public function __call(string $name, array $arguments): void
            {
                $arguments[0]->set('from.call', fn() => $name);
            }
        };
        $container = $this->createContainer();

        new Application($this->createConfig(providers: [$provider::class]), $container);

        $this->assertSame('register', $container->get('from.call'));
    }

    public function testConstructorRejectsMissingRoutesFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Routes file not found: /nonexistent/routes.php');

        new Application(new Config('/app', '/nonexistent/routes.php', [], []), $this->createContainer());
    }

    public function testResolvingRoutingMiddlewareWhileRegisteringRoutesExplainsBootOrder(): void
    {
        $routes = '<?php return fn($r, $c) => $c->get(Solo\Application\RoutingMiddleware::class);';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('RoutingMiddleware cannot be resolved before the router is built');

        new Application($this->createConfig(routes: $routes), $this->createContainer());
    }

    public function testResolvingTheRouterInAProviderExplainsBootOrder(): void
    {
        $provider = new class {
            public function register(WritableContainerInterface $container): void
            {
                $container->get(Router::class);
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Router cannot be resolved before the router is built');

        new Application($this->createConfig(providers: [$provider::class]));
    }

    public function testAutowiringTheUrlGeneratorWhileRegisteringRoutesExplainsBootOrder(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Router cannot be resolved before the router is built');

        $routes = '<?php return fn($r, $c) => $c->get(Solo\Router\UrlGenerator::class);';
        new Application($this->createConfig(routes: $routes));
    }

    public function testTheBuiltRouterTakesPrecedenceOverProviderBindings(): void
    {
        $provider = new class {
            public function register(WritableContainerInterface $container): void
            {
                $container->set(Router::class, static fn() => throw new LogicException('Wrong router'));
            }
        };

        $app = new Application($this->createConfig(providers: [$provider::class]));

        $this->assertSame($app->router, $app->container->get(Router::class));
    }

    public function testConstructorRejectsRoutesFileThatDoesNotReturnCallable(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('must return a callable, int returned');

        new Application($this->createConfig(routes: '<?php return 42;'), $this->createContainer());
    }

    public function testRoutesFileCannotReachApplication(): void
    {
        // The file returns null, which fails to load, if $this leaks into it
        $config = $this->createConfig(routes: '<?php return isset($this) ? null : function ($router): void {};');

        $this->expectNotToPerformAssertions();

        new Application($config, $this->createContainer());
    }

    public function testRoutesFileReceivesContainer(): void
    {
        $container = $this->createContainer();
        $routes = '<?php return fn($router, $container) => $container->set("from.routes", fn() => "yes");';

        new Application($this->createConfig(routes: $routes), $container);

        $this->assertSame('yes', $container->get('from.routes'));
    }

    public function testRelativeRoutesPathIsLookedUpInIncludePath(): void
    {
        $dir = sys_get_temp_dir() . '/include_' . uniqid();
        $file = 'routes_' . uniqid() . '.php';
        mkdir($dir);
        file_put_contents("$dir/$file", '<?php return fn($r, $container) => $container->set("loaded", fn() => true);');
        $includePath = (string) set_include_path($dir . PATH_SEPARATOR . get_include_path());
        $container = $this->createContainer();

        try {
            new Application(new Config('/app', $file, [], []), $container);
        } finally {
            set_include_path($includePath);
            unlink("$dir/$file");
            rmdir($dir);
        }

        $this->assertTrue($container->get('loaded'));
    }

    public function testMissingRouteCacheIsCreatedWithoutWarnings(): void
    {
        $cache = $this->createCachePath();
        $config = $this->createConfig(routesCachePath: $cache);

        // A custom error handler also receives warnings suppressed with @.
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        }, E_WARNING);

        try {
            new Application($config, $this->createContainer());
        } finally {
            restore_error_handler();
        }

        $this->assertFileExists($cache);
    }

    public function testRoutesFileRunsOnlyWhenTheRouteCacheIsWritten(): void
    {
        $cache = $this->createCachePath();
        $routes = <<<'PHP'
            <?php return function ($router, $container): void {
                $router->get('/users/{id}', 'App\ShowUser');
                $container->set('from.routes', fn() => true);
            };
            PHP;
        $config = $this->createConfig(routes: $routes, routesCachePath: $cache);

        new Application($config, $writing = $this->createContainer());
        $app = new Application($config, $reading = $this->createContainer());

        $this->assertTrue($writing->has('from.routes'));
        $this->assertFalse($reading->has('from.routes'));
        $result = $app->router->resolve('GET', '/users/7');
        $this->assertInstanceOf(Matched::class, $result);
        $this->assertSame('App\ShowUser', $result->route->handler);
        $this->assertSame(['id' => '7'], $result->params);
    }

    /** @return array<string, array{string}> */
    public static function conflictingCachePaths(): array
    {
        return [
            'same path' => ['%s/%s'],
            'relative segment' => ['%s/./%s'],
            'file URI' => ['file://%s/%s'],
        ];
    }

    #[DataProvider('conflictingCachePaths')]
    public function testRouteCacheCannotOverwriteTheRoutesFile(string $pattern): void
    {
        $routes = '<?php return fn($r) => $r->get("/users", "users");';
        $file = $this->createRoutesFile($routes);
        $cache = sprintf($pattern, dirname($file), basename($file));

        $this->assertCacheRejected(new Config('/app', $file, [], [], $cache), $cache);
        $this->assertSame($routes, file_get_contents($file));
    }

    public function testRouteCacheCannotOverwriteAnIncludedRoutesFile(): void
    {
        $routes = '<?php return fn($r) => $r->get("/users", "users");';
        $section = $this->createRoutesFile($routes);
        $config = $this->createConfig(
            routes: '<?php return fn($r) => (require ' . var_export($section, true) . ')($r);',
            routesCachePath: $section,
        );

        $this->assertCacheRejected($config, $section);
        $this->assertSame($routes, file_get_contents($section));
    }

    public function testUnrelatedPhpFileIsRejectedBeforeItCanRun(): void
    {
        $file = $this->createRoutesFile('<?php throw new LogicException("Unexpected include");');

        $this->assertCacheRejected($this->createConfig(routesCachePath: $file), $file);
    }

    public function testCacheCannotOverwriteAFileWrittenByTheRoutesCallback(): void
    {
        $cache = $this->createCachePath();
        $routes = '<?php return fn() => file_put_contents(' . var_export($cache, true) . ', "keep me");';
        $config = $this->createConfig(routes: $routes, routesCachePath: $cache);

        $this->assertCacheRejected($config, $cache);
        $this->assertSame('keep me', file_get_contents($cache));
    }

    private function assertCacheRejected(Config $config, string $path): void
    {
        try {
            new Application($config, $this->createContainer());
            $this->fail('An unrelated file was accepted as the route cache');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(UnsafeRouteCacheException::class, $e);
            $this->assertStringContainsString($path, $e->getMessage());
        }
    }

    public function testUnreadableCacheIsBypassedWithoutReplacingIt(): void
    {
        $source = '<?php return ["format" => -1, "routes" => []];';
        $cache = $this->createCachePath();
        file_put_contents($cache, $source);
        chmod($cache, 0200);
        if (is_readable($cache)) {
            $this->markTestSkipped('Requires a user without permission to read a write-only file');
        }

        $app = new Application($this->createConfig(
            routes: '<?php return fn($r) => $r->get("/users", "users");',
            routesCachePath: $cache,
        ));

        $this->assertInstanceOf(Matched::class, $app->router->resolve('GET', '/users'));
        chmod($cache, 0600);
        $this->assertSame($source, file_get_contents($cache));
    }

    /** @return array<string, array{string}> */
    public static function oldCaches(): array
    {
        return [
            'empty file' => [''],
            'only the opening tag' => ["<?php\n"],
            'truncated header' => ["<?php return ['format' => 2,\n"],
            'var_export from Router 4.0 and 4.1' => [
                '<?php return ' . var_export(['format' => -1, 'routes' => []], true) . ';',
            ],
            'compact export from Router 4.2' => ["<?php return ['format'=>-1,'routes'=>[]];"],
            'short array with whitespace' => ['<?php return ["format" => -1, "routes" => []];'],
        ];
    }

    #[DataProvider('oldCaches')]
    public function testRebuildsAnIncompatibleCacheInADifferentFile(string $contents): void
    {
        $cache = $this->createCachePath();
        file_put_contents($cache, $contents);
        $config = $this->createConfig(
            routes: '<?php return fn($r) => $r->get("/users", "users");',
            routesCachePath: $cache,
        );

        new Application($config, $this->createContainer());
        $cached = new Application(new Config('/app', '/missing.php', [], [], $cache), $this->createContainer());

        $this->assertInstanceOf(Matched::class, $cached->router->resolve('GET', '/users'));
    }

    public function testHandleReturnsResponseWithoutEmitting(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $request = $this->createRequestWithRoute(fn() => $response);

        $app = new Application($this->createConfig(), $this->createContainer());

        $this->assertSame($response, $app->handle($request));
    }

    public function testHandleLetsOtherExceptionsThrough(): void
    {
        $request = $this->createRequestWithRoute(fn() => throw new RuntimeException('Handler failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Handler failed');

        (new Application($this->createConfig(), $this->createContainer()))->handle($request);
    }

    public function testRunUsesRequestFromContainerWhenNotProvided(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $request = $this->createRequestWithRoute(fn() => $response);

        $emitter = $this->createMock(EmitterInterface::class);
        $emitter->expects($this->once())->method('emit')->with($this->identicalTo($response));

        $container = $this->createContainer($request, $emitter);

        $app = new Application($this->createConfig(), $container);
        $app->run();
    }

    public function testRunResolvesEmitterAfterHandling(): void
    {
        $default = $this->createMock(EmitterInterface::class);
        $default->expects($this->never())->method('emit');
        $streaming = $this->createMock(EmitterInterface::class);
        $streaming->expects($this->once())->method('emit');
        $container = $this->createContainer(emitter: $default);

        // The handler picks another emitter for its response, e.g. to stream it
        $request = $this->createRequestWithRoute(function ($request, $response) use ($container, $streaming) {
            $container->set(EmitterInterface::class, fn() => $streaming);
            return $response;
        });

        (new Application($this->createConfig(), $container))->run($request);
    }

    public function testRunWithMiddleware(): void
    {
        $modifiedResponse = $this->createStub(ResponseInterface::class);
        $request = $this->createRequestWithRoute(fn($req, $res, $params) => $res);

        $middleware = $this->createStub(MiddlewareInterface::class);
        $middleware->method('process')->willReturn($modifiedResponse);

        $emitter = $this->createMock(EmitterInterface::class);
        $emitter->expects($this->once())->method('emit')->with($this->identicalTo($modifiedResponse));

        $container = $this->createContainer($request, $emitter);
        $container->set('TestMiddleware', fn() => $middleware);

        $app = new Application(
            $this->createConfig(middleware: ['TestMiddleware']),
            $container,
        );
        $app->run($request);
    }

    /**
     * @param array<class-string> $providers
     * @param array<MiddlewareInterface|callable|string> $middleware
     */
    private function createConfig(
        array $providers = [],
        array $middleware = [],
        string $routes = '<?php return function ($router): void {};',
        ?string $routesCachePath = null,
    ): Config {
        return new Config(
            basePath: '/app',
            routesPath: $this->createRoutesFile($routes),
            providers: $providers,
            middleware: $middleware,
            routesCachePath: $routesCachePath,
        );
    }

    private function createRoutesFile(string $routes): string
    {
        $file = sys_get_temp_dir() . '/test_routes_' . uniqid() . '.php';
        file_put_contents($file, $routes);
        $this->routesFiles[] = $file;

        return $file;
    }

    /** A path for a route cache file, deleted after the test */
    private function createCachePath(): string
    {
        $cache = sys_get_temp_dir() . '/test_routes_cache_' . uniqid() . '.php';
        $this->routesFiles[] = $cache;

        return $cache;
    }

    private function createContainer(
        ?ServerRequestInterface $request = null,
        ?EmitterInterface $emitter = null,
    ): WritableContainerInterface {
        $container = new Container();
        $container->set(ResponseFactoryInterface::class, fn() => new Psr17Factory());
        if ($request !== null) {
            $container->set(ServerRequestInterface::class, fn() => $request);
        }
        if ($emitter !== null) {
            $container->set(EmitterInterface::class, fn() => $emitter);
        }
        return $container;
    }

    private function createRequestWithRoute(callable $handler): ServerRequestInterface
    {
        return (new Psr17Factory())->createServerRequest('GET', '/')
            ->withAttribute(RequestAttribute::HANDLER, $handler);
    }
}
