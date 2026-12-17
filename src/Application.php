<?php

declare(strict_types=1);

namespace Solo\Application;

use InvalidArgumentException;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Contracts\Http\EmitterInterface;
use Solo\Router\Router;

final readonly class Application implements RequestHandlerInterface
{
    public WritableContainerInterface $container;

    /** The router holding the routes; RoutingMiddleware gets it directly, not through the container */
    public Router $router;

    public function __construct(
        public Config $config,
        ?WritableContainerInterface $container = null
    ) {
        $container ??= $this->createDefaultContainer();
        $this->container = $container;

        // A delegating container may give factories its inner container. Always resolve through the outer one.
        $container->set(Config::class, static fn() => $config);
        $container->set(ContainerInterface::class, static fn() => $container);
        $container->set(WritableContainerInterface::class, static fn() => $container);
        $container->set(RouteDispatcher::class, static fn() => new RouteDispatcher(
            $container,
            $container->get(ResponseFactoryInterface::class),
        ));

        // Prevent autowiring Router (including through UrlGenerator) until the route table exists.
        $container->set(Router::class, static fn() => throw new LogicException(
            'Router cannot be resolved before the router is built'
        ));

        // Providers can override this factory, but the router only exists after they run.
        /** @var Router|null $router */
        $router = null;
        $container->set(RoutingMiddleware::class, static function () use (&$router, $container): RoutingMiddleware {
            if ($router === null) {
                throw new LogicException('RoutingMiddleware cannot be resolved before the router is built');
            }

            return new RoutingMiddleware($router, $container);
        });
        $container->set(RoutingErrorMiddleware::class, static fn() => new RoutingErrorMiddleware(
            $container->get(ResponseFactoryInterface::class),
        ));
        // The fallback around the pipeline. By default it follows the RoutingErrorMiddleware binding.
        $container->set(
            RoutingErrorHandlerInterface::class,
            static fn() => $container->get(RoutingErrorMiddleware::class),
        );

        $this->registerProviders();
        $router = (new RouteLoader($config, $container))->load();
        $this->router = $router;
        $container->set(Router::class, static fn() => $router);
    }

    private function createDefaultContainer(): WritableContainerInterface
    {
        if (!class_exists(\Solo\Container\Container::class)) {
            throw new RuntimeException(
                'No container provided. Install solophp/container or pass your own WritableContainerInterface.'
            );
        }

        return new \Solo\Container\Container();
    }

    private function registerProviders(): void
    {
        foreach ($this->config->providers as $providerClass) {
            $register = [new $providerClass(), 'register'];

            if (!is_callable($register)) {
                throw new InvalidArgumentException(
                    "Service provider $providerClass must have a public register() method"
                );
            }

            $register($this->container);
        }
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pipeline = (new MiddlewarePipeline($this->container, $this->container->get(RouteDispatcher::class)))
            ->addFromArray($this->config->middleware);

        // Answers a routing error that no middleware caught, outside every middleware
        return $this->container->get(RoutingErrorHandlerInterface::class)->process($request, $pipeline);
    }

    public function run(?ServerRequestInterface $request = null): void
    {
        $request ??= $this->container->get(ServerRequestInterface::class);
        $response = $this->handle($request);

        // Resolved after handling, so the request can still replace the emitter, e.g. to stream
        $this->container->get(EmitterInterface::class)->emit($response);
    }
}
