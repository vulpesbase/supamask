<?php

namespace Supamask\Security;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use UnexpectedValueException;
use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Contracts\BlocklistInterface;
use Throwable;

/** Reads persistent block records for one request-time IP evaluation. */
final class PersistentBlocklist implements BlocklistInterface
{
    private Closure $clock;

    /**
     * @param null|callable():DateTimeImmutable $clock Optional clock for deterministic tests.
     */
    public function __construct(
        private BlockRecordStoreInterface $store,
        private IpMatcher $matcher = new IpMatcher(),
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null
            ? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'))
            : Closure::fromCallable($clock);
    }

    public function contains(string $ip): bool
    {
        try {
            $records = $this->store->all();
        } catch (Throwable $exception) {
            throw new BlockRecordStoreException('Unable to read persistent block records.', 0, $exception);
        }

        try {
            $query = $this->matcher->normalizeAddress($ip);
        } catch (InvalidArgumentException) {
            // Continue through stored identities below so malformed persisted
            // data and storage failures are still surfaced, but no invalid
            // address can match a valid block rule.
            $query = '';
        }

        $now = ($this->clock)();
        if (!$now instanceof DateTimeImmutable) {
            throw new UnexpectedValueException('Persistent blocklist clock must return a DateTimeImmutable value.');
        }
        $now = $now->setTimezone(new DateTimeZone('UTC'));

        foreach ($records as $record) {
            if (!$record instanceof BlockRecord) {
                throw new BlockRecordStoreException('Persistent block store returned an invalid record.');
            }

            try {
                $matches = $this->matcher->matchesStoredIdentity($query, $record->identity);
            } catch (InvalidArgumentException $exception) {
                throw new BlockRecordStoreException('Persistent block store returned an invalid identity.', 0, $exception);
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
}
