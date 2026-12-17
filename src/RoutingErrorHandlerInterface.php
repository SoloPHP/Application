<?php

declare(strict_types=1);

namespace Solo\Application;

use Psr\Http\Server\MiddlewareInterface;

/** Wraps the whole application pipeline to handle routing errors that escape it. */
interface RoutingErrorHandlerInterface extends MiddlewareInterface
{
}
