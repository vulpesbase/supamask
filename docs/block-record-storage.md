# Persistent IP block storage and manager

Supamask can optionally persist runtime IP blocks. No store is created or read unless an application explicitly constructs and injects one. This guide covers the storage contract, manager, and request-time integration; it does not configure trusted routes or custom deny pages.

## Storage contract and record shape

`Supamask\Contracts\BlockRecordStoreInterface` is independent of JSON, filesystems, and databases. Implementations provide:

- `all(): array` returning a list of `BlockRecord` values.
- `add(BlockRecord $record): bool` returning `true` when inserted and `false` when the identity already exists.
- `remove(string $identity): bool` removing the exact normalized identity, or returning `false` when absent.

Adapters must serialize concurrent mutations and preserve the first record on duplicate identity. Storage failures should throw `BlockRecordStoreException` (or another throwable; request-time evaluation treats a failed read as unavailable and denies).

`Supamask\Security\BlockRecord` contains:

| Field | Type | Meaning |
| --- | --- | --- |
| `identity` | `string` | Required normalized IP address or CIDR. Exact IP and CIDR identities are distinct. |
| `createdAt` | `DateTimeImmutable` | Required creation instant. |
| `expiresAt` | `?DateTimeImmutable` | Optional expiry instant. A record is active only while current time is earlier. |
| `reason` | `?string` | Optional operator/application reason. |
| `source` | `?array<string, scalar|null>` | Optional framework-neutral source metadata. |

Stores compare identity bytes exactly and do not normalize addresses. The manager and enforcement path use the shared `IpMatcher` normalization rules. Record listing includes expired records; expiry is ignored during matching and no query performs cleanup writes.

## Standalone JSON store

Construct the store with an absolute path selected by the application. Keep the path stable between requests and outside the public web root:

```php
use Supamask\Security\JsonFileBlockRecordStore;

$store = new JsonFileBlockRecordStore(
    dirname(__DIR__) . '/var/supamask/blocks.json'
);
```

The JSON file, parent directories, and `<path>.lock` sidecar are created only when a mutation occurs. There is deliberately no implicit path or automatic default store. Reading a missing store returns an empty list without creating files.

The store uses shared locks for reads and exclusive locks for mutations. Each update is written to a unique temporary file in the same directory, flushed, synchronized where `fsync()` is available, and renamed over the store. There is no unlink/copy fallback: a failed replacement raises `BlockRecordStoreException` and preserves the old authoritative file. The filesystem must support the locking semantics used by PHP (`flock`); network and unusual virtual filesystems should be verified in the deployment environment.

Malformed or unsupported JSON is a storage error. It is never silently treated as an empty list.

## Runtime manager

Inject any `BlockRecordStoreInterface` implementation into `BlockManager`. The optional clock callable returns `DateTimeImmutable` and is useful for deterministic tests; applications normally omit it.

```php
use DateTimeImmutable;
use DateTimeZone;
use Supamask\Security\BlockManager;

$blocks = new BlockManager($store);

// Exact address only; CIDR notation is rejected here.
$inserted = $blocks->blockIp(
    '2001:db8::42',
    expiresAt: new DateTimeImmutable('+1 day', new DateTimeZone('UTC')),
    reason: 'abuse report',
    source: ['application' => 'storefront', 'case' => 'case-123'],
);

// CIDR ranges require the explicit range operation.
$insertedRange = $blocks->blockCidr('198.51.100.0/24', reason: 'abuse range');

$wasRemoved = $blocks->unblock('198.51.100.0/24');
$isBlocked = $blocks->isBlocked('198.51.100.42');
$records = $blocks->listBlocks(); // list<BlockRecord>, including expired records
```

Public signatures:

- `blockIp(string $ip, ?DateTimeImmutable $expiresAt = null, ?string $reason = null, ?array $source = null): bool`
- `blockCidr(string $cidr, ?DateTimeImmutable $expiresAt = null, ?string $reason = null, ?array $source = null): bool`
- `unblock(string $identity): bool`
- `isBlocked(string $ip): bool`
- `listBlocks(): array`

Invalid IP/CIDR input to block and unblock operations raises `InvalidArgumentException`. Invalid query addresses return `false`. Exact addresses are normalized to PHP's canonical packed-address representation. CIDR input requires one slash and a decimal prefix within the selected address family's range; network host bits are cleared, and the prefix is rendered without leading zeroes. IPv4 and IPv6 families never match each other. In particular, a dotted-decimal IPv4-mapped IPv6 address supplied directly to `BlockManager::isBlocked()` remains IPv6 and does not match an IPv4 CIDR. Request-time `ClientIpResolver` normalization of mapped peer/forwarded values is separate. An explicitly valid `/0` is supported. Malformed stored identities raise a store exception rather than being skipped.

`true` from either block operation means a new record was inserted; `false` means a duplicate identity already existed, and the original creation time, expiry, reason, and source remain unchanged. `unblock()` returns `true` only when an exact normalized identity was removed. Unblocking a missing identity returns `false`; blocking it later creates a new record. `isBlocked()` returns `true` for an active exact or CIDR match. An expiry equal to or earlier than the current instant is inactive.

## Request-time enforcement

Pass the same store implementation to `Supamask::boot()` as its optional second argument. This makes persisted records available to a newly constructed request evaluator in each PHP request; no manager instance, static state, or process-local cache is used.

```php
use Supamask\Security\JsonFileBlockRecordStore;
use Supamask\Supamask;

$store = new JsonFileBlockRecordStore(dirname(__DIR__) . '/var/supamask/blocks.json');

Supamask::boot([
    'ip_blocking' => ['enabled' => true],
], $store);
```

The same can be done with a custom database adapter implementing only `BlockRecordStoreInterface`; Supamask has no PDO or database dependency. An application can use that adapter with `BlockManager` and inject it into `Supamask::boot($config, $store)`.

Without the second argument, persistent storage is not initialized or consulted and existing AntiRed and configured `ip_blocking.rules` behavior remains unchanged. If an explicitly configured store cannot be read or contains invalid records, the IP middleware fails closed using the configured DENY response. It records the safe decision reason `block_store_unavailable`; filesystem paths, stored JSON, and exception details are not sent to visitors. The existing IP-block middleware position and DENY precedence are unchanged.
