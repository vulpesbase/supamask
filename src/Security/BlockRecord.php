<?php

namespace Supamask\Security;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Immutable block data shared by storage adapters.
 *
 * `identity` is a canonical IP address or CIDR string. It must already be
 * normalized before construction; stores compare it exactly and do not perform
 * IP parsing or normalization. Timestamps are represented as UTC instants.
 */
final class BlockRecord
{
    /**
     * @param array<string, scalar|null>|null $source Optional source/application metadata.
     */
    public function __construct(
        public readonly string $identity,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $expiresAt = null,
        public readonly ?string $reason = null,
        public readonly ?array $source = null,
    ) {
        if ($identity === '' || trim($identity) !== $identity) {
            throw new InvalidArgumentException('Block record identity must be non-empty and normalized.');
        }

        if ($source !== null) {
            foreach ($source as $key => $value) {
                if (
                    !is_string($key) ||
                    (!is_scalar($value) && $value !== null) ||
                    (is_float($value) && !is_finite($value))
                ) {
                    throw new InvalidArgumentException('Block record source metadata must contain scalar values.');
                }
            }
        }
    }

    /** @return array{identity:string,created_at:string,expires_at:?string,reason:?string,source:?array<string,scalar|null>} */
    public function toArray(): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'identity' => $this->identity,
            'created_at' => $this->createdAt->setTimezone($utc)->format('Y-m-d\\TH:i:s.u\\Z'),
            'expires_at' => $this->expiresAt?->setTimezone($utc)->format('Y-m-d\\TH:i:s.u\\Z'),
            'reason' => $this->reason,
            'source' => $this->source,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $expectedKeys = ['identity', 'created_at', 'expires_at', 'reason', 'source'];
        $keys = array_keys($data);
        sort($keys);
        sort($expectedKeys);

        if ($keys !== $expectedKeys) {
            throw new InvalidArgumentException('Block record has an invalid field set.');
        }

        if (
            !is_string($data['identity']) ||
            !is_string($data['created_at']) ||
            ($data['expires_at'] !== null && !is_string($data['expires_at'])) ||
            ($data['reason'] !== null && !is_string($data['reason'])) ||
            ($data['source'] !== null && !is_array($data['source']))
        ) {
            throw new InvalidArgumentException('Block record has invalid field types.');
        }

        $source = $data['source'];
        if (is_array($source)) {
            foreach ($source as $key => $value) {
                if (
                    !is_string($key) ||
                    (!is_scalar($value) && $value !== null) ||
                    (is_float($value) && !is_finite($value))
                ) {
                    throw new InvalidArgumentException('Block record source metadata must contain scalar values.');
                }
            }
        }

        return new self(
            $data['identity'],
            self::parseUtcTimestamp($data['created_at']),
            $data['expires_at'] === null ? null : self::parseUtcTimestamp($data['expires_at']),
            $data['reason'],
            $source,
        );
    }

    private static function parseUtcTimestamp(string $value): DateTimeImmutable
    {
        $format = '!Y-m-d\\TH:i:s.u\\Z';
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $date === false ||
            ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            $date->format('Y-m-d\\TH:i:s.u\\Z') !== $value
        ) {
            throw new InvalidArgumentException('Block record timestamp is not a valid UTC timestamp.');
        }

        return $date;
    }
}
