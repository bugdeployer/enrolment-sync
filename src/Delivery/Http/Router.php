<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Http;

final class Router
{
    /** @var array<string, array<string, callable(Request): Response>> */
    private array $routes = [];

    /**
     * @param callable(Request): Response $handler
     */
    public function add(string $method, string $path, callable $handler): void
    {
        $this->routes[$path][strtoupper($method)] = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $methods = $this->routes[$request->path] ?? null;
        if ($methods === null) {
            return Response::error(404, 'not_found', 'The requested resource does not exist.');
        }

        $handler = $methods[$request->method] ?? null;
        if ($handler === null) {
            return Response::error(
                405,
                'method_not_allowed',
                'This method is not supported for the requested resource.',
                [],
                ['Allow' => implode(', ', array_keys($methods))]
            );
        }

        return $handler($request);
    }
}
