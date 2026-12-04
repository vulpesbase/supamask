<?php

namespace Supamask\Security;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use UnexpectedValueException;
use Supamask\Contracts\BlockRecordStoreInterface;

/** Application-facing operations for persistent IP and CIDR blocks. */
final class BlockManager
{
    private Closure $clock;

    /**
     * @param null|callable():DateTimeImmutable $clock Optional clock for deterministic expiry behavior.
     */
    public function __construct(
        private BlockRecordStoreInterface $store,
        ?callable $clock = null,
        private IpMatcher $matcher = new IpMatcher(),
    ) {
        $this->clock = $clock === null
            ? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'))
            : Closure::fromCallable($clock);
    }

    /**
     * Store an exact IP address block; returns false when that identity exists.
     *
     * @param array<string, scalar|null>|null $source
     */
    public function blockIp(
        string $ip,
        ?DateTimeImmutable $expiresAt = null,
        ?string $reason = null,
        ?array $source = null,
    ): bool {
        $identity = $this->matcher->normalizeAddress($ip);
        return $this->store->add(new BlockRecord($identity, $this->now(), $expiresAt, $reason, $source));
    }

    /**
     * Store an explicit CIDR range block; returns false when that identity exists.
     *
     * @param array<string, scalar|null>|null $source
     */
    public function blockCidr(
        string $cidr,
        ?DateTimeImmutable $expiresAt = null,
        ?string $reason = null,
        ?array $source = null,
    ): bool {
        $identity = $this->matcher->normalizeCidr($cidr);
        return $this->store->add(new BlockRecord($identity, $this->now(), $expiresAt, $reason, $source));
    }

    /** Remove an exact IP or CIDR identity; false means no matching record existed. */
    public function unblock(string $identity): bool
    {
        return $this->store->remove($this->matcher->normalizeIdentity($identity));
    }

    /** Return whether a valid IP matches a non-expired stored block. */
    public function isBlocked(string $ip): bool
    {
        try {
            $query = $this->matcher->normalizeAddress($ip);
        } catch (InvalidArgumentException) {
            return false;
        }
        $now = $this->now();

        foreach ($this->store->all() as $record) {
            if (!$record instanceof BlockRecord) {
                throw new BlockRecordStoreException('Block-record store returned an invalid record.');
            }
            try {
                $matches = $this->matcher->matchesStoredIdentity($query, $record->identity);
            } catch (InvalidArgumentException $exception) {
                throw new BlockRecordStoreException('Block-record store returned an invalid identity.', 0, $exception);
            }
            if ($record->expiresAt !== null && $record->expiresAt <= $now) {
                continue;
            }
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /** @return list<BlockRecord> Stored records, including expired records. */
    public function listBlocks(): array
    {
        $records = $this->store->all();
        foreach ($records as $record) {
            if (!$record instanceof BlockRecord) {
                throw new BlockRecordStoreException('Block-record store returned an invalid record.');
            }

            try {
                $identity = $this->matcher->normalizeIdentity($record->identity);
            } catch (InvalidArgumentException $exception) {
                throw new BlockRecordStoreException('Block-record store returned an invalid identity.', 0, $exception);
            }

            if ($identity !== $record->identity) {
                throw new BlockRecordStoreException('Block-record store returned a non-normalized identity.');
            }
        }

        return array_values($records);
    }

    private function now(): DateTimeImmutable
    {
        $now = ($this->clock)();
        if (!$now instanceof DateTimeImmutable) {
            throw new UnexpectedValueException('Block manager clock must return a DateTimeImmutable value.');
        }

        return $now->setTimezone(new DateTimeZone('UTC'));
    }
}
