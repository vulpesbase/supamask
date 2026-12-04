<?php

namespace Supamask\Tests\Unit\Security;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Security\BlockManager;
use Supamask\Security\BlockRecord;
use Supamask\Security\BlockRecordStoreException;
use Supamask\Security\JsonFileBlockRecordStore;
use Supamask\Security\PersistentBlocklist;
use Supamask\Tests\Fixtures\InMemoryBlockRecordStore;

final class PersistentBlocklistTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'supamask-persistent-blocklist-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->directory);
        parent::tearDown();
    }

    public function testPersistentBlocklistMatchesExactAndCidrAndAllowsUnrelatedAddress(): void
    {
        $store = new InMemoryBlockRecordStore();
        $manager = $this->manager($store);
        $manager->blockIp('192.0.2.10');
        $manager->blockCidr('2001:db8:abcd::/48');
        $evaluator = new PersistentBlocklist($store, clock: $this->clock());

        self::assertTrue($evaluator->contains('192.0.2.10'));
        self::assertTrue($evaluator->contains('2001:db8:abcd::1'));
        self::assertFalse($evaluator->contains('192.0.2.11'));
        self::assertFalse($evaluator->contains('invalid address'));
    }

    public function testPersistentBlocklistIgnoresExpiredRecords(): void
    {
        $store = new InMemoryBlockRecordStore();
        $manager = $this->manager($store);
        $manager->blockIp('192.0.2.20', new DateTimeImmutable('2026-12-04T10:00:00Z'));
        $evaluator = new PersistentBlocklist($store, clock: $this->clock());

        self::assertFalse($evaluator->contains('192.0.2.20'));
        self::assertCount(1, $manager->listBlocks(), 'Enforcement must not perform cleanup writes.');
    }

    public function testJsonRecordsAreVisibleToNewEvaluatorAndSeparateProcess(): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'blocks.json';
        $manager = new BlockManager(new JsonFileBlockRecordStore($path), $this->clock());
        self::assertTrue($manager->blockCidr('198.51.100.42/24'));

        $newEvaluator = new PersistentBlocklist(new JsonFileBlockRecordStore($path), clock: $this->clock());
        self::assertTrue($newEvaluator->contains('198.51.100.8'));

        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'BlockRecordStoreWorker.php',
            'contains',
            $path,
            '198.51.100.8',
        ];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($process, 'Unable to start persistent blocklist verification process.');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $stderr);
        self::assertSame("blocked\n", $stdout);
    }

    public function testCustomContractOnlyAdapterCanBeEvaluated(): void
    {
        $adapter = new InMemoryBlockRecordStore();
        $adapter->add(new BlockRecord('203.0.113.7', new DateTimeImmutable('2026-12-04T09:00:00Z')));
        $evaluator = new PersistentBlocklist($adapter, clock: $this->clock());

        self::assertTrue($evaluator->contains('203.0.113.7'));
        self::assertNotInstanceOf(JsonFileBlockRecordStore::class, $adapter);
    }

    public function testStorageReadFailureIsExplicit(): void
    {
        $brokenStore = new class implements BlockRecordStoreInterface {
            public function all(): array
            {
                throw new \RuntimeException('private storage failure detail');
            }

            public function add(BlockRecord $record): bool
            {
                return false;
            }

            public function remove(string $identity): bool
            {
                return false;
            }
        };

        try {
            (new PersistentBlocklist($brokenStore, clock: $this->clock()))->contains('203.0.113.8');
            self::fail('Storage failure should not be treated as an empty store.');
        } catch (BlockRecordStoreException $exception) {
            self::assertSame('Unable to read persistent block records.', $exception->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }
    }

    public function testInvalidQueryDoesNotHidePersistentReadFailure(): void
    {
        $brokenStore = new class implements BlockRecordStoreInterface {
            public function all(): array
            {
                throw new \RuntimeException('private storage failure detail');
            }

            public function add(BlockRecord $record): bool
            {
                return false;
            }

            public function remove(string $identity): bool
            {
                return false;
            }
        };

        $this->expectException(BlockRecordStoreException::class);
        (new PersistentBlocklist($brokenStore, clock: $this->clock()))->contains('invalid address');
    }

    public function testCorruptJsonIsExplicitlyAStoreFailure(): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'blocks.json';
        mkdir($this->directory, 0700, true);
        file_put_contents($path, '{invalid json');

        $this->expectException(BlockRecordStoreException::class);
        (new PersistentBlocklist(new JsonFileBlockRecordStore($path), clock: $this->clock()))->contains('203.0.113.8');
    }

    private function manager(BlockRecordStoreInterface $store): BlockManager
    {
        return new BlockManager($store, $this->clock());
    }

    private function clock(): \Closure
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00.000000Z');
        return static fn (): DateTimeImmutable => $now;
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
