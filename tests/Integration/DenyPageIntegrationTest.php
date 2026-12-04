<?php

namespace Supamask\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Supamask\Core\Config;
use Supamask\Core\Kernel;
use Supamask\Http\DenyResponseFactory;
use Supamask\Http\Request;

final class DenyPageIntegrationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'supamask-deny-integration-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $_SERVER = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        $this->removeTree($this->directory);
        parent::tearDown();
    }

    public function testCustomPageAndStatusApplyToKernelDenyWithRequiredHeaders(): void
    {
        $page = $this->directory . DIRECTORY_SEPARATOR . 'deny.html';
        $html = '<!doctype html><h1>Unavailable</h1>';
        file_put_contents($page, $html);
        $kernel = $this->kernel([
            'responses' => ['deny' => [
                'html_file' => $page,
                'status' => 429,
                'headers' => ['X-Customer-Response' => 'blocked'],
            ]],
        ], '192.0.2.10');

        $response = $kernel->handle(new Request());

        self::assertNotNull($response);
        self::assertSame(429, $response->status());
        self::assertSame($html, $response->body());
        self::assertSame('text/html; charset=UTF-8', $response->headers()['Content-Type']);
        self::assertSame('no-store', $response->headers()['Cache-Control']);
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
        self::assertSame('blocked', $response->headers()['X-Customer-Response']);
    }

    public function testCustomPageDoesNotAffectAllowedRequests(): void
    {
        $page = $this->directory . DIRECTORY_SEPARATOR . 'deny.html';
        file_put_contents($page, '<h1>Denied</h1>');
        $kernel = $this->kernel(['responses' => ['deny' => ['html_file' => $page]]], '192.0.2.11');

        self::assertNull($kernel->handle(new Request()));
    }

    public function testCustomPageDoesNotAffectChallengeResponses(): void
    {
        $page = $this->directory . DIRECTORY_SEPARATOR . 'deny.html';
        file_put_contents($page, '<h1>Denied</h1>');
        $kernel = $this->kernel([
            'ip_blocking' => ['enabled' => false],
            'challenge' => [
                'middleware' => ['enabled' => true],
                'protection' => ['enabled' => true, 'paths' => ['/protected']],
            ],
            'responses' => ['deny' => ['html_file' => $page]],
        ], '192.0.2.12', '/protected');

        $response = $kernel->handle(new Request());

        self::assertNotNull($response);
        self::assertNotSame(403, $response->status());
        self::assertNotSame($page, $response->body());
        self::assertArrayNotHasKey('X-Content-Type-Options', $response->headers());
    }

    public function testMissingCustomPageStillDeniesWithConfiguredStatusAndFallback(): void
    {
        $kernel = $this->kernel([
            'responses' => ['deny' => [
                'html_file' => $this->directory . DIRECTORY_SEPARATOR . 'missing.html',
                'status' => 451,
            ]],
        ], '192.0.2.13');

        $response = $kernel->handle(new Request());

        self::assertNotNull($response);
        self::assertSame(451, $response->status());
        self::assertSame(DenyResponseFactory::FALLBACK_BODY, $response->body());
    }

    private function kernel(array $overrides, string $ip, string $uri = '/'): Kernel
    {
        $_SERVER = [
            'REMOTE_ADDR' => $ip,
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'example.test',
        ];
        return new Kernel(new Config(array_replace_recursive([
            'ip_blocking' => ['enabled' => true, 'antired' => false, 'rules' => ['192.0.2.10', '192.0.2.13']],
            'bot_blocking' => ['enabled' => false],
            'challenge' => [
                'middleware' => ['enabled' => false],
                'protection' => ['enabled' => false],
            ],
        ], $overrides)));
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            if (file_exists($path) || is_link($path)) {
                @unlink($path);
            }
            return;
        }
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                $this->removeTree($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($path);
    }
}
