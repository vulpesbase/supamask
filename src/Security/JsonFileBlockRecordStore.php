<?php

namespace Supamask\Security;

use JsonException;
use Supamask\Contracts\BlockRecordStoreInterface;
use Throwable;

/**
 * JSON-file-backed block-record store for applications without a database adapter.
 *
 * The path is explicit and must be an absolute path in a private application
 * directory. The store also uses a stable `<path>.lock` sidecar. Reads lock that
 * sidecar shared; mutations lock it exclusively before reading and replacing
 * the JSON file. The JSON file and its temporary replacement are in the same
 * directory so rename remains on one filesystem.
 */
class JsonFileBlockRecordStore implements BlockRecordStoreInterface
{
    private string $lockPath;

    public function __construct(private string $path)
    {
        if ($path === '' || str_contains($path, "\0") || basename($path) === '') {
            throw new \InvalidArgumentException('Block-record storage path must name a file.');
        }

        if (!$this->isAbsolutePath($path)) {
            throw new \InvalidArgumentException('Block-record storage path must be absolute.');
        }

        $this->lockPath = $path . '.lock';
    }

    /** @return list<BlockRecord> */
    public function all(): array
    {
        $this->assertSafePaths();

        // A read of a never-created store must not create either the JSON file
        // or its lock sidecar. The absence check is a valid read before any
        // writer has created/acquired the sidecar.
        if ($this->canReturnEmptyWithoutLock()) {
            return [];
        }

        return $this->withLock(LOCK_SH, fn (): array => $this->readUnlocked());
    }

    public function add(BlockRecord $record): bool
    {
        $this->ensureDirectory();

        return $this->withLock(LOCK_EX, function () use ($record): bool {
            $records = $this->readUnlocked();
            foreach ($records as $existing) {
                if ($existing->identity === $record->identity) {
                    return false;
                }
            }

            $records[] = $record;
            $this->writeUnlocked($records);
            return true;
        });
    }

    public function remove(string $identity): bool
    {
        if ($identity === '' || trim($identity) !== $identity) {
            throw new \InvalidArgumentException('Block-record identity must be non-empty and normalized.');
        }

        $this->ensureDirectory();

        return $this->withLock(LOCK_EX, function () use ($identity): bool {
            $records = $this->readUnlocked();
            $remaining = array_values(array_filter(
                $records,
                static fn (BlockRecord $record): bool => $record->identity !== $identity,
            ));

            if (count($remaining) === count($records)) {
                return false;
            }

            $this->writeUnlocked($remaining);
            return true;
        });
    }

    /** @return list<BlockRecord> */
    private function readUnlocked(): array
    {
        $this->assertSafePaths();

        if (!file_exists($this->path)) {
            return [];
        }

        if (!is_file($this->path)) {
            throw new BlockRecordStoreException('Block-record storage path is not a regular file.');
        }

        $json = @file_get_contents($this->path);
        if (!is_string($json)) {
            throw new BlockRecordStoreException('Unable to read block-record storage file.');
        }

        try {
            $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new BlockRecordStoreException('Block-record storage contains invalid JSON.', 0, $exception);
        }

        if (!is_array($document)) {
            throw new BlockRecordStoreException('Block-record storage has an unsupported or invalid structure.');
        }

        $documentKeys = array_keys($document);
        sort($documentKeys);
        if (
            $documentKeys !== ['records', 'version'] ||
            $document['version'] !== 1 ||
            !is_array($document['records']) ||
            !array_is_list($document['records'])
        ) {
            throw new BlockRecordStoreException('Block-record storage has an unsupported or invalid structure.');
        }

        $records = [];
        $identities = [];
        foreach ($document['records'] as $data) {
            if (!is_array($data)) {
                throw new BlockRecordStoreException('Block-record storage contains an invalid record.');
            }

            try {
                $record = BlockRecord::fromArray($data);
            } catch (\InvalidArgumentException $exception) {
                throw new BlockRecordStoreException('Block-record storage contains an invalid record.', 0, $exception);
            }

            if (isset($identities[$record->identity])) {
                throw new BlockRecordStoreException('Block-record storage contains duplicate identities.');
            }

            $identities[$record->identity] = true;
            $records[] = $record;
        }

        return $records;
    }

    /** @param list<BlockRecord> $records */
    private function writeUnlocked(array $records): void
    {
        $this->assertSafePaths();
        $this->ensureDirectory();

        try {
            $json = json_encode([
                'version' => 1,
                'records' => array_map(static fn (BlockRecord $record): array => $record->toArray(), $records),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        } catch (JsonException $exception) {
            throw new BlockRecordStoreException('Unable to encode block-record storage.', 0, $exception);
        }

        [$temporaryPath, $handle] = $this->createTemporaryFile();
        try {
            $this->writeFully($handle, $json);
            if (!@fflush($handle)) {
                throw new BlockRecordStoreException('Unable to flush temporary block-record storage.');
            }
            if (function_exists('fsync') && !@fsync($handle)) {
                throw new BlockRecordStoreException('Unable to synchronize temporary block-record storage.');
            }
            if (!@fclose($handle)) {
                $handle = null;
                throw new BlockRecordStoreException('Unable to close temporary block-record storage.');
            }
            $handle = null;

            $this->replaceAtomically($temporaryPath);
            $temporaryPath = null;
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if ($temporaryPath !== null && (file_exists($temporaryPath) || is_link($temporaryPath))) {
                if (!@unlink($temporaryPath)) {
                    throw new BlockRecordStoreException('Unable to remove temporary block-record storage.');
                }
            }
        }
    }

    /**
     * Replace the authoritative file with one same-directory rename.
     *
     * There is deliberately no unlink/copy fallback: if replacement fails,
     * rename leaves the existing destination authoritative and this operation
     * fails explicitly. Windows requires an existing destination to be
     * writable for replacement; a denied replacement therefore keeps the old
     * file instead of exposing a partial copy.
     */
    protected function replaceAtomically(string $temporaryPath): void
    {
        if (!@rename($temporaryPath, $this->path)) {
            throw new BlockRecordStoreException('Unable to atomically replace block-record storage.');
        }
    }

    /** @return array{string, resource} */
    private function createTemporaryFile(): array
    {
        $directory = dirname($this->path);
        $prefix = '.' . basename($this->path) . '.tmp-';

        for ($attempt = 0; $attempt < 8; $attempt++) {
            try {
                $candidate = $directory . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(12));
            } catch (Throwable $exception) {
                throw new BlockRecordStoreException('Unable to create a temporary block-record path.', 0, $exception);
            }

            $handle = @fopen($candidate, 'x+b');
            if (is_resource($handle)) {
                if (PHP_OS_FAMILY !== 'Windows' && !@chmod($candidate, 0600)) {
                    $closed = @fclose($handle);
                    if ((file_exists($candidate) || is_link($candidate)) && !@unlink($candidate)) {
                        throw new BlockRecordStoreException('Unable to remove temporary block-record storage after a permission failure.');
                    }
                    if (!$closed) {
                        throw new BlockRecordStoreException('Unable to close temporary block-record storage after a permission failure.');
                    }
                    throw new BlockRecordStoreException('Unable to restrict temporary block-record file permissions.');
                }

                return [$candidate, $handle];
            }

            if (!file_exists($candidate)) {
                throw new BlockRecordStoreException('Unable to create temporary block-record storage.');
            }
        }

        throw new BlockRecordStoreException('Unable to allocate a unique temporary block-record file.');
    }

    /** @param resource $handle */
    private function writeFully($handle, string $contents): void
    {
        $length = strlen($contents);
        $offset = 0;

        while ($offset < $length) {
            $written = @fwrite($handle, substr($contents, $offset));
            if (!is_int($written) || $written < 1) {
                throw new BlockRecordStoreException('Unable to write temporary block-record storage.');
            }
            $offset += $written;
        }
    }

    private function withLock(int $operation, callable $callback): mixed
    {
        $this->ensureDirectory();
        $this->assertSafePaths();

        $handle = @fopen($this->lockPath, 'c+b');
        if (!is_resource($handle)) {
            throw new BlockRecordStoreException('Unable to open block-record lock file.');
        }

        $locked = false;
        try {
            if (!@flock($handle, $operation)) {
                throw new BlockRecordStoreException('Unable to lock block-record storage.');
            }
            $locked = true;

            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($this->lockPath, 0600)) {
                throw new BlockRecordStoreException('Unable to restrict block-record lock-file permissions.');
            }

            return $callback();
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }
    }

    private function canReturnEmptyWithoutLock(): bool
    {
        clearstatcache(true, $this->path);
        clearstatcache(true, $this->lockPath);

        if (is_link($this->path) || is_link($this->lockPath)) {
            throw new BlockRecordStoreException('Block-record storage paths cannot be symbolic links.');
        }

        $directory = dirname($this->path);
        if (file_exists($directory) && !is_dir($directory)) {
            throw new BlockRecordStoreException('Block-record storage parent path is not a directory.');
        }
        if (is_dir($directory) && !is_readable($directory)) {
            throw new BlockRecordStoreException('Block-record storage directory is not readable.');
        }

        return !file_exists($this->path) && !file_exists($this->lockPath);
    }

    private function ensureDirectory(): void
    {
        $directory = dirname($this->path);
        clearstatcache(true, $directory);
        if (is_dir($directory)) {
            return;
        }
        if (file_exists($directory) || is_link($directory)) {
            // A concurrent recursive mkdir can become visible between these
            // metadata checks. Refresh once before classifying it as a file.
            clearstatcache(true, $directory);
            if (is_dir($directory)) {
                return;
            }
            throw new BlockRecordStoreException('Block-record storage parent path is not a directory.');
        }
        if (!@mkdir($directory, 0700, true)) {
            // Another process may have created the directory between the
            // existence check and mkdir. Refresh PHP's stat cache before
            // deciding whether that race was successful.
            clearstatcache(true, $directory);
            if (!is_dir($directory)) {
                if (file_exists($directory) || is_link($directory)) {
                    throw new BlockRecordStoreException('Block-record storage parent path is not a directory.');
                }
                throw new BlockRecordStoreException('Unable to create block-record storage directory.');
            }
        }
        if (!is_writable($directory)) {
            throw new BlockRecordStoreException('Block-record storage directory is not writable.');
        }
    }

    private function assertSafePaths(): void
    {
        if (is_link($this->path) || is_link($this->lockPath)) {
            throw new BlockRecordStoreException('Block-record storage paths cannot be symbolic links.');
        }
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
