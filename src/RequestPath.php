<?php

declare(strict_types=1);

namespace Solo\Application;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Preserves the path as sent for error messages and prepares it for route matching.
 *
 * @internal
 */
final class RequestPath
{
    public static function sent(ServerRequestInterface $request): string
    {
        $path = $request->getUri()->getPath();

        return str_starts_with($path, '/') ? $path : '/' . $path;
    }

    /**
     * Decode non-ASCII bytes so "/café" matches. Keep ASCII escapes like "%2F" and "%61"
     * intact until after matching so routing sees the same path structure as earlier middleware.
     */
    public static function forMatching(string $path): string
    {
        if (!str_contains($path, '%')) {
            return $path;
        }

        return preg_replace_callback(
            '/(?:%[89A-Fa-f][0-9A-Fa-f])+/',
            static fn(array $bytes): string => rawurldecode($bytes[0]),
            $path
        ) ?? $path;
    }
}
