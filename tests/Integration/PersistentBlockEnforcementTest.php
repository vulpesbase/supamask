<?php

namespace Supamask\Tests\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Supamask\Core\Config;
use Supamask\Core\Kernel;
use Supamask\Http\DenyResponseFactory;
use Supamask\Http\Request;
use Supamask\Security\BlockManager;
use Supamask\Security\JsonFileBlockRecordStore;

final class PersistentBlockEnforcementTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'supamask-kernel-blocks-' . bin2hex(random_bytes(8));
        $_SERVER = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        $this->removeTree($this->directory);
        parent::tearDown();
    }

    public function testManagerCreatedExactAndCidrBlocksAreEnforcedByKernel(): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'blocks.json';
        $store = new JsonFileBlockRecordStore($path);
        $manager = new BlockManager($store);
        self::assertTrue($manager->blockIp('198.51.100.20'));
        self::assertTrue($manager->blockCidr('203.0.113.128/25'));

        self::assertSame(403, $this->kernel($store, '198.51.100.20')->handle(new Request())?->status());
        self::assertSame(403, $this->kernel(new JsonFileBlockRecordStore($path), '203.0.113.200')->handle(new Request())?->status());
        self::assertNull($this->kernel(new JsonFileBlockRecordStore($path), '198.51.100.21')->handle(new Request()));
    }

    public function testExpiredPersistentBlockDoesNotDeny(): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'blocks.json';
        $store = new JsonFileBlockRecordStore($path);
        $manager = new BlockManager($store);
        $manager->blockIp('198.51.100.30', new DateTimeImmutable('2000-01-01T00:00:00Z'));

        self::assertNull($this->kernel($store, '198.51.100.30')->handle(new Request()));
    }

    public function testCorruptPersistentStoreFailsClosedWithoutExposingDetails(): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'blocks.json';
        mkdir($this->directory, 0700, true);
        file_put_contents($path, '{"private":"database path or record contents"');

        $response = $this->kernel(new JsonFileBlockRecordStore($path), '198.51.100.40')->handle(new Request());

        self::assertNotNull($response);
        self::assertSame(403, $response->status());
        self::assertSame(DenyResponseFactory::FALLBACK_BODY, $response->body());
        self::assertStringNotContainsString('private', $response->body());
    }

    public function testNoPersistentStorePreservesExistingCustomBlocklistBehavior(): void
    {
        $allowed = $this->kernel(null, '198.51.100.50')->handle(new Request());
        self::assertNull($allowed);

        $_SERVER = ['REMOTE_ADDR' => '198.51.100.51'];
        $configured = new Kernel(new Config([
            'ip_blocking' => ['antired' => false, 'rules' => ['198.51.100.0/24']],
            'bot_blocking' => ['enabled' => false],
        ]));
        self::assertSame(403, $configured->handle(new Request())?->status());
    }

    private function kernel(?JsonFileBlockRecordStore $store, string $ip): Kernel
    {
        $_SERVER = ['REMOTE_ADDR' => $ip, 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test'];
        return new Kernel(new Config([
            'ip_blocking' => ['enabled' => true, 'antired' => false, 'rules' => []],
            'bot_blocking' => ['enabled' => false],
        ]), null, null, null, null, $store);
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
