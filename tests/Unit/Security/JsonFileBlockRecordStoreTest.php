<?php

namespace Supamask\Tests\Unit\Security;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Security\BlockRecord;
use Supamask\Security\BlockRecordStoreException;
use Supamask\Security\JsonFileBlockRecordStore;

final class JsonFileBlockRecordStoreTest extends TestCase
{
    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'supamask-block-store-' . bin2hex(random_bytes(8));
        $this->path = $this->directory . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'blocks.json';
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->directory);
        parent::tearDown();
    }

    public function testMissingFileIsEmptyAndReadDoesNotCreateStorage(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);

        self::assertSame([], $store->all());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testAddAndRetrieveRecordsWithOptionalMetadata(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        $createdAt = new DateTimeImmutable('2026-12-04T10:00:00.123456Z');
        $expiresAt = new DateTimeImmutable('2027-01-04T10:00:00.000000Z');
        $record = new BlockRecord(
            '2001:db8::1/128',
            $createdAt,
            $expiresAt,
            'operator request',
            ['application' => 'example-app', 'actor' => 'telegram-operator'],
        );

        self::assertTrue($store->add($record));
        $stored = $store->all();

        self::assertCount(1, $stored);
        self::assertSame($record->identity, $stored[0]->identity);
        self::assertSame('2026-12-04T10:00:00.123456Z', $stored[0]->createdAt->format('Y-m-d\\TH:i:s.u\\Z'));
        self::assertSame('2027-01-04T10:00:00.000000Z', $stored[0]->expiresAt?->format('Y-m-d\\TH:i:s.u\\Z'));
        self::assertSame($record->reason, $stored[0]->reason);
        self::assertSame($record->source, $stored[0]->source);
        self::assertFileExists($this->path);
        self::assertFileExists($this->path . '.lock');
    }

    public function testRemoveUsesNormalizedIdentity(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        $store->add($this->record('192.0.2.10'));
        $store->add($this->record('2001:db8::10'));

        self::assertTrue($store->remove('192.0.2.10'));
        self::assertFalse($store->remove('192.0.2.10'));
        self::assertSame(['2001:db8::10'], array_map(
            static fn (BlockRecord $record): string => $record->identity,
            $store->all(),
        ));
    }

    public function testDuplicateAdditionReturnsFalseAndPreservesFirstRecord(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        $original = new BlockRecord('192.0.2.11', new DateTimeImmutable('2026-12-04T10:00:00Z'), null, 'first');
        $duplicate = new BlockRecord('192.0.2.11', new DateTimeImmutable('2026-12-04T11:00:00Z'), null, 'second');

        self::assertTrue($store->add($original));
        self::assertFalse($store->add($duplicate));
        self::assertCount(1, $store->all());
        self::assertSame('first', $store->all()[0]->reason);
        self::assertSame('2026-12-04T10:00:00.000000Z', $store->all()[0]->createdAt->format('Y-m-d\\TH:i:s.u\\Z'));
    }

    public function testDataPersistsAcrossSeparatePhpProcesses(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        $store->add(new BlockRecord(
            '203.0.113.42',
            new DateTimeImmutable('2026-12-04T10:00:00Z'),
            null,
            'persisted',
            ['source' => 'process-test'],
        ));

        $result = $this->runWorker('list', $this->path);
        self::assertSame(0, $result['exit_code']);
        $records = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('203.0.113.42', $records[0]['identity'] ?? null);
        self::assertSame('persisted', $records[0]['reason'] ?? null);
        self::assertSame(['source' => 'process-test'], $records[0]['source'] ?? null);
    }

    public function testConcurrentMutationsAreSerializedWithoutLostOrDuplicateRecords(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        // Isolate mutation/lock contention from the independent first-use
        // directory-creation race on Windows filesystems.
        $this->makeDirectory(dirname($this->path));
        $identities = [
            '192.0.2.20',
            '192.0.2.21',
            '192.0.2.22',
            '192.0.2.23',
            '198.51.100.9',
            '198.51.100.9',
            '198.51.100.9',
            '198.51.100.9',
        ];
        $workers = [];

        foreach ($identities as $identity) {
            $workers[] = $this->startBarrierWorker($this->path, $identity);
        }

        foreach ($workers as $worker) {
            self::assertSame("READY\n", fgets($worker['pipes'][1]));
        }
        foreach ($workers as $worker) {
            fwrite($worker['pipes'][0], "GO\n");
            fclose($worker['pipes'][0]);
        }

        $outcomes = [];
        foreach ($workers as $worker) {
            $outcomes[] = trim(stream_get_contents($worker['pipes'][1]));
            $stderr = stream_get_contents($worker['pipes'][2]);
            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);
            self::assertSame(0, proc_close($worker['process']), $stderr);
        }

        self::assertSame(5, count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === 'INSERTED')));
        self::assertSame(3, count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === 'DUPLICATE')));
        self::assertCount(5, $store->all());
        self::assertCount(5, array_unique(array_map(
            static fn (BlockRecord $record): string => $record->identity,
            $store->all(),
        )));
    }

    public function testCorruptJsonFailsExplicitlyWithoutReplacingFile(): void
    {
        $this->makeDirectory(dirname($this->path));
        file_put_contents($this->path, '{not valid json');
        $store = new JsonFileBlockRecordStore($this->path);

        try {
            $store->all();
            self::fail('Expected corrupt JSON to raise a storage exception.');
        } catch (BlockRecordStoreException $exception) {
            self::assertStringContainsString('invalid JSON', $exception->getMessage());
        }

        self::assertSame('{not valid json', file_get_contents($this->path));
    }

    public function testWriteFailurePreservesExistingData(): void
    {
        $parentFile = $this->directory . DIRECTORY_SEPARATOR . 'not-a-directory';
        $this->makeDirectory($this->directory);
        file_put_contents($parentFile, 'occupied');
        $store = new JsonFileBlockRecordStore($parentFile . DIRECTORY_SEPARATOR . 'blocks.json');

        try {
            $store->add($this->record('192.0.2.30'));
            self::fail('Expected an invalid parent path to fail explicitly.');
        } catch (BlockRecordStoreException) {
            self::assertSame('occupied', file_get_contents($parentFile));
        }
    }

    public function testFailedAtomicReplacementPreservesAuthoritativeFile(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        $store->add($this->record('192.0.2.40'));
        $originalBytes = file_get_contents($this->path);
        $failingStore = new class($this->path) extends JsonFileBlockRecordStore {
            protected function replaceAtomically(string $temporaryPath): void
            {
                throw new BlockRecordStoreException('Simulated atomic replacement failure.');
            }
        };

        try {
            $failingStore->add($this->record('192.0.2.41'));
            self::fail('Expected replacement failure.');
        } catch (BlockRecordStoreException $exception) {
            self::assertSame('Simulated atomic replacement failure.', $exception->getMessage());
        }

        self::assertSame($originalBytes, file_get_contents($this->path));
        self::assertSame(['192.0.2.40'], array_map(
            static fn (BlockRecord $record): string => $record->identity,
            $store->all(),
        ));
        self::assertSame([], glob(dirname($this->path) . DIRECTORY_SEPARATOR . '.' . basename($this->path) . '.tmp-*'));
    }

    public function testPathHandlingUsesPlatformDirectorySeparatorsAndCreatesOnFirstMutation(): void
    {
        $store = new JsonFileBlockRecordStore($this->path);
        self::assertSame([], $store->all());
        self::assertDirectoryDoesNotExist(dirname($this->path));

        self::assertTrue($store->add($this->record('192.0.2.50')));
        self::assertDirectoryExists(dirname($this->path));
        self::assertSame('192.0.2.50', $store->all()[0]->identity);
    }

    public function testCustomImplementationCanSatisfyPublicContractWithoutExtendingJsonStore(): void
    {
        $customStore = new class implements BlockRecordStoreInterface {
            /** @var array<string, BlockRecord> */
            private array $records = [];

            public function all(): array
            {
                return array_values($this->records);
            }

            public function add(BlockRecord $record): bool
            {
                if (isset($this->records[$record->identity])) {
                    return false;
                }
                $this->records[$record->identity] = $record;
                return true;
            }

            public function remove(string $identity): bool
            {
                if (!isset($this->records[$identity])) {
                    return false;
                }
                unset($this->records[$identity]);
                return true;
            }
        };

        self::assertInstanceOf(BlockRecordStoreInterface::class, $customStore);
        self::assertNotInstanceOf(JsonFileBlockRecordStore::class, $customStore);
        self::assertTrue($customStore->add($this->record('192.0.2.60')));
        self::assertCount(1, $customStore->all());
        self::assertTrue($customStore->remove('192.0.2.60'));
    }

    private function record(string $identity): BlockRecord
    {
        return new BlockRecord($identity, new DateTimeImmutable('2026-12-04T10:00:00Z'));
    }

    /** @return array{exit_code:int,stdout:string,stderr:string} */
    private function runWorker(string $mode, string $path): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'BlockRecordStoreWorker.php', $mode, $path];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($process, 'Unable to start storage worker process.');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit_code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @return array{process:resource,pipes:array<int,resource>} */
    private function startBarrierWorker(string $path, string $identity): array
    {
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'BlockRecordStoreWorker.php',
            'barrier-add',
            $path,
            $identity,
        ];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($process, 'Unable to start concurrent storage worker.');

        return ['process' => $process, 'pipes' => $pipes];
    }

    private function makeDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            self::fail('Unable to create test directory.');
        }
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
