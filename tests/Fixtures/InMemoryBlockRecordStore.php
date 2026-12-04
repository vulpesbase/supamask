<?php

namespace Supamask\Tests\Fixtures;

use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Security\BlockRecord;

final class InMemoryBlockRecordStore implements BlockRecordStoreInterface
{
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
}
