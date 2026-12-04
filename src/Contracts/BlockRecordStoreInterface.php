<?php

namespace Supamask\Contracts;

use Supamask\Security\BlockRecord;

/**
 * Persistent storage contract for normalized IP/CIDR block records.
 *
 * Implementations must serialize concurrent mutations so additions and
 * removals cannot overwrite one another. Record identity is supplied already
 * normalized by the caller and is compared byte-for-byte. Adding an existing
 * identity must be idempotent: return false and preserve the existing record.
 */
interface BlockRecordStoreInterface
{
    /** @return list<BlockRecord> Records in implementation-defined stable order. */
    public function all(): array;

    /**
     * Add a record, returning false if its normalized identity already exists.
     *
     * @return bool True when inserted, false for an existing identity.
     */
    public function add(BlockRecord $record): bool;

    /** Remove a record by its already-normalized identity. */
    public function remove(string $identity): bool;
}
