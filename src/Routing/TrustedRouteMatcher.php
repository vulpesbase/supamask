<?php

namespace Supamask\Routing;

use InvalidArgumentException;
use Supamask\Http\Request;

/** Matches explicitly configured exact request paths and HTTP methods. */
final class TrustedRouteMatcher
{
    /** @var array<string, array<string, true>> */
    private array $routes = [];

    /** @param mixed $configuration */
    public function __construct(mixed $configuration)
    {
        if (!is_array($configuration) || !array_is_list($configuration)) {
            throw new InvalidArgumentException('trusted_routes must be a list of route declarations.');
        }

        foreach ($configuration as $route) {
            if (!is_array($route)) {
                throw new InvalidArgumentException('Each trusted route must be a route declaration array.');
            }

            $keys = array_keys($route);
            sort($keys);
            if ($keys !== ['methods', 'path']) {
                throw new InvalidArgumentException('Each trusted route must define only path and methods.');
            }

            if (!is_string($route['path'])) {
                throw new InvalidArgumentException('Trusted route path must be a string.');
            }
            $path = $this->validatePath($route['path']);

            if (!is_array($route['methods']) || !array_is_list($route['methods']) || $route['methods'] === []) {
                throw new InvalidArgumentException('Trusted route methods must be a non-empty list.');
            }

            foreach ($route['methods'] as $method) {
                if (!is_string($method) || $method === '') {
                    throw new InvalidArgumentException('Trusted route methods must be non-empty strings.');
                }

                $normalizedMethod = strtoupper($method);
                if (
                    $normalizedMethod === '*' ||
                    preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/D', $normalizedMethod) !== 1
                ) {
                    throw new InvalidArgumentException('Trusted route method is invalid.');
                }

                $this->routes[$path][$normalizedMethod] = true;
            }
        }
    }

    public function matches(Request $request): bool
    {
        $target = $request->suppliedRequestTarget();
        $method = $request->suppliedMethod();
        if ($target === null || $method === null || $method === '') {
            return false;
        }

        $path = $this->requestPath($target);
        if ($path === null) {
            return false;
        }

        $normalizedMethod = strtoupper($method);
        if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/D', $normalizedMethod) !== 1) {
            return false;
        }

        return isset($this->routes[$path][$normalizedMethod]);
    }

    private function validatePath(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('Trusted route path must be an origin-form absolute path.');
        }
        if (strpbrk($path, "?#\\\0\r\n") !== false || preg_match('/[\x01-\x1f\x7f]/', $path) === 1) {
            throw new InvalidArgumentException('Trusted route path contains disallowed characters.');
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $path) === 1) {
            throw new InvalidArgumentException('Trusted route path contains malformed percent encoding.');
        }
        if (preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) === 1) {
            throw new InvalidArgumentException('Trusted route path cannot contain dot segments.');
        }
        if (str_contains($path, '*')) {
            throw new InvalidArgumentException('Trusted route paths cannot contain wildcards.');
        }

        return $path;
    }

    private function requestPath(string $target): ?string
    {
        if ($target === '' || $target[0] !== '/' || str_starts_with($target, '//')) {
            return null;
        }

        $queryPosition = strpos($target, '?');
        $path = $queryPosition === false ? $target : substr($target, 0, $queryPosition);
        if ($path === '' || str_contains($path, '#') || str_contains($path, "\\") || preg_match('/[\x00-\x20\x7f]/', $path) === 1) {
            return null;
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $path) === 1) {
            return null;
        }

        return $path;
    }
}
