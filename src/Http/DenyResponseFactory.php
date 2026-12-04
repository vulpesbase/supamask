<?php

namespace Supamask\Http;

use Supamask\Core\Config;

/** Creates static HTML responses for final DENY decisions. */
final class DenyResponseFactory
{
    public const FALLBACK_BODY = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Access denied</title>
</head>
<body>
    <main>
        <h1>Access denied</h1>
        <p>The requested resource is unavailable.</p>
    </main>
</body>
</html>
HTML;

    private const DEFAULT_STATUS = 403;
    private const REQUIRED_HEADERS = [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(private Config $config)
    {
    }

    public function create(): Response
    {
        $configuration = $this->config->get('responses.deny', []);
        if (!is_array($configuration)) {
            $configuration = [];
        }

        $status = $this->validStatus($configuration['status'] ?? null);
        $body = self::FALLBACK_BODY;
        $pagePath = $configuration['html_file'] ?? null;

        if ($pagePath !== null) {
            $body = $this->readStaticHtml($pagePath) ?? self::FALLBACK_BODY;
        } elseif ($this->config->has('responses.deny.body') && is_string($configuration['body'] ?? null)) {
            // Keep the legacy literal-body setting working for applications
            // that explicitly configured it. The library default is the
            // built-in HTML page above.
            $body = $configuration['body'];
        }

        return new Response($status, $body, $this->headers($configuration['headers'] ?? []));
    }

    private function validStatus(mixed $status): int
    {
        return is_int($status) && $status >= 400 && $status <= 599
            ? $status
            : self::DEFAULT_STATUS;
    }

    private function headers(mixed $configured): array
    {
        $headers = [];
        if (is_array($configured)) {
            foreach ($configured as $name => $value) {
                if (
                    !is_string($name) ||
                    !preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', $name) ||
                    (!is_string($value) && !is_int($value))
                ) {
                    continue;
                }

                $value = (string) $value;
                if (preg_match('/[\r\n\x00]/', $value)) {
                    continue;
                }

                $headers[$name] = $value;
            }
        }

        foreach (array_keys($headers) as $name) {
            foreach (self::REQUIRED_HEADERS as $requiredName => $_) {
                if (strcasecmp($name, $requiredName) === 0) {
                    unset($headers[$name]);
                    break;
                }
            }
        }

        return array_merge($headers, self::REQUIRED_HEADERS);
    }

    private function readStaticHtml(mixed $path): ?string
    {
        if (!is_string($path) || $path === '' || str_contains($path, "\0") || !$this->isAbsolutePath($path)) {
            return null;
        }

        clearstatcache(true, $path);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            return null;
        }

        try {
            $before = @fstat($handle);
            if (!$this->isRegularFileStat($before)) {
                return null;
            }

            $contents = @stream_get_contents($handle);
            $after = @fstat($handle);
            if (
                !is_string($contents) ||
                !feof($handle) ||
                !$this->isRegularFileStat($after) ||
                $before['size'] !== strlen($contents) ||
                $after['size'] !== $before['size']
            ) {
                return null;
            }

            return $contents;
        } finally {
            @fclose($handle);
        }
    }

    private function isRegularFileStat(mixed $stat): bool
    {
        return is_array($stat) && isset($stat['mode'], $stat['size']) && (($stat['mode'] & 0170000) === 0100000);
    }

    private function isAbsolutePath(string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1 ||
                str_starts_with($path, '\\\\') ||
                str_starts_with($path, '//');
        }

        return str_starts_with($path, DIRECTORY_SEPARATOR);
    }
}
