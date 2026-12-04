<?php

namespace Supamask\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Supamask\Core\Config;
use Supamask\Http\DenyResponseFactory;

final class DenyResponseFactoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'supamask-deny-page-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->directory);
        parent::tearDown();
    }

    public function testNoCustomPageUsesNeutralBuiltInFallbackAndRequiredHeaders(): void
    {
        $response = (new DenyResponseFactory(new Config([])))->create();

        self::assertSame(403, $response->status());
        self::assertSame(DenyResponseFactory::FALLBACK_BODY, $response->body());
        self::assertSame([
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $response->headers());
        self::assertStringNotContainsString('REMOTE_ADDR', $response->body());
        self::assertStringNotContainsString('reason', strtolower($response->body()));
        self::assertStringNotContainsString('<script', strtolower($response->body()));
        self::assertStringNotContainsString('http://', strtolower($response->body()));
        self::assertStringNotContainsString('https://', strtolower($response->body()));
    }

    public function testValidCustomHtmlIsReturnedExactlyAsStaticText(): void
    {
        $contents = "<!doctype html>\n<h1>Custom denial</h1>\n";
        $path = $this->writePage($contents);

        $response = $this->factory(['html_file' => $path])->create();

        self::assertSame($contents, $response->body());
        self::assertSame('text/html; charset=UTF-8', $response->headers()['Content-Type']);
    }

    public function testPhpLookingContentIsReturnedWithoutExecutingSideEffects(): void
    {
        $marker = $this->directory . DIRECTORY_SEPARATOR . 'executed.txt';
        $contents = '<?php file_put_contents(' . var_export($marker, true) . ", 'executed'); ?>";
        $path = $this->writePage($contents);

        $response = $this->factory(['html_file' => $path])->create();

        self::assertSame($contents, $response->body());
        self::assertFileDoesNotExist($marker);
    }

    public function testEmptyCustomDocumentIsServedAsAnEmptyBody(): void
    {
        $path = $this->writePage('');

        self::assertSame('', $this->factory(['html_file' => $path])->create()->body());
    }

    public function testMissingDirectoryRelativeAndInvalidTypePathsUseFallback(): void
    {
        $directoryPath = $this->directory . DIRECTORY_SEPARATOR . 'folder';
        mkdir($directoryPath);
        $cases = [
            'missing' => $this->directory . DIRECTORY_SEPARATOR . 'missing.html',
            'directory' => $directoryPath,
            'relative' => 'relative-deny.html',
            'empty' => '',
            'wrong type' => ['not-a-path'],
        ];

        foreach ($cases as $name => $path) {
            self::assertSame(
                DenyResponseFactory::FALLBACK_BODY,
                $this->factory(['html_file' => $path])->create()->body(),
                'Unexpected body for ' . $name . ' custom page configuration.',
            );
        }
    }

    public function testMalformedDenyConfigurationUsesFallback(): void
    {
        $response = (new DenyResponseFactory(new Config(['responses' => ['deny' => 'invalid']])))->create();

        self::assertSame(403, $response->status());
        self::assertSame(DenyResponseFactory::FALLBACK_BODY, $response->body());
    }

    public function testUnreadableFileUsesFallbackWhenPermissionsCanBeRestricted(): void
    {
        $path = $this->writePage('<h1>not readable</h1>');
        if (PHP_OS_FAMILY === 'Windows' || !@chmod($path, 0000) || is_readable($path)) {
            @chmod($path, 0600);
            self::markTestSkipped('This environment cannot reliably create an unreadable file.');
        }

        try {
            self::assertSame(DenyResponseFactory::FALLBACK_BODY, $this->factory(['html_file' => $path])->create()->body());
        } finally {
            @chmod($path, 0600);
        }
    }

    public function testDefaultAndValidConfiguredErrorStatuses(): void
    {
        self::assertSame(403, $this->factory()->create()->status());

        $custom = $this->factory(['status' => 429, 'html_file' => $this->writePage('<p>429</p>')])->create();
        self::assertSame(429, $custom->status());

        $fallback = $this->factory(['status' => 451, 'html_file' => $this->directory . '/missing.html'])->create();
        self::assertSame(451, $fallback->status());
        self::assertSame(DenyResponseFactory::FALLBACK_BODY, $fallback->body());
    }

    public function testInvalidStatusesUseSafeDefault(): void
    {
        foreach ([200, 302, 399, 600, 99, '429', 429.0, false, null] as $status) {
            self::assertSame(
                403,
                $this->factory(['status' => $status])->create()->status(),
                'Invalid status must use 403.',
            );
        }
    }

    public function testRequiredHeadersOverrideDuplicatesAndPreserveSafeCustomHeaders(): void
    {
        $response = $this->factory(['headers' => [
            'content-type' => 'text/plain',
            'cache-control' => 'public',
            'X-Content-Type-Options' => 'unsafe',
            'X-Application' => 'example',
            "X-Bad\r\nHeader" => 'invalid',
        ]])->create();

        self::assertSame('text/html; charset=UTF-8', $response->headers()['Content-Type']);
        self::assertSame('no-store', $response->headers()['Cache-Control']);
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
        self::assertSame('example', $response->headers()['X-Application']);
        self::assertCount(1, array_filter(array_keys($response->headers()), static fn (string $key): bool => strcasecmp($key, 'content-type') === 0));
        self::assertCount(1, array_filter(array_keys($response->headers()), static fn (string $key): bool => strcasecmp($key, 'cache-control') === 0));
        self::assertCount(1, array_filter(array_keys($response->headers()), static fn (string $key): bool => strcasecmp($key, 'x-content-type-options') === 0));
    }

    public function testExplicitLegacyBodySettingRemainsSupported(): void
    {
        $response = $this->factory(['body' => 'Legacy denial body'])->create();
        self::assertSame('Legacy denial body', $response->body());
    }

    private function factory(array $deny = []): DenyResponseFactory
    {
        return new DenyResponseFactory(new Config(['responses' => ['deny' => $deny]]));
    }

    private function writePage(string $contents): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'deny-' . bin2hex(random_bytes(5)) . '.html';
        file_put_contents($path, $contents);
        return $path;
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
