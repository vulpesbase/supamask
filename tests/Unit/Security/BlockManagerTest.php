<?php

namespace Supamask\Tests\Unit\Security;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Supamask\Security\BlockManager;
use Supamask\Security\BlockRecord;
use Supamask\Security\BlockRecordStoreException;
use Supamask\Tests\Fixtures\InMemoryBlockRecordStore;

final class BlockManagerTest extends TestCase
{
    private DateTimeImmutable $now;
    private InMemoryBlockRecordStore $store;
    private BlockManager $manager;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-04T10:00:00.000000Z');
        $this->store = new InMemoryBlockRecordStore();
        $fixedNow = $this->now;
        $this->manager = new BlockManager($this->store, static fn (): DateTimeImmutable => $fixedNow);
    }

    public function testBlocksNormalizedIpv4AndIpv6ExactAddresses(): void
    {
        self::assertTrue($this->manager->blockIp('192.0.2.10'));
        self::assertTrue($this->manager->blockIp('2001:0db8:0:0:0:0:0:1'));
        self::assertTrue($this->manager->isBlocked('192.0.2.10'));
        self::assertTrue($this->manager->isBlocked('2001:db8::1'));
        self::assertSame(['192.0.2.10', '2001:db8::1'], array_map(
            static fn (BlockRecord $record): string => $record->identity,
            $this->manager->listBlocks(),
        ));
    }

    public function testBlocksNormalizedIpv4AndIpv6CidrRanges(): void
    {
        self::assertTrue($this->manager->blockCidr('192.0.2.129/24'));
        self::assertTrue($this->manager->blockCidr('2001:db8:abcd::1/48'));
        self::assertTrue($this->manager->isBlocked('192.0.2.1'));
        self::assertTrue($this->manager->isBlocked('2001:db8:abcd:ffff::1'));
        self::assertFalse($this->manager->isBlocked('192.0.3.1'));
        self::assertSame(['192.0.2.0/24', '2001:db8:abcd::/48'], array_map(
            static fn (BlockRecord $record): string => $record->identity,
            $this->manager->listBlocks(),
        ));
    }

    #[DataProvider('invalidAddresses')]
    public function testRejectsInvalidExactAddresses(string $address): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->blockIp($address);
    }

    public static function invalidAddresses(): array
    {
        return [
            'text' => ['not-an-ip'],
            'ipv4 octet out of range' => ['192.0.2.999'],
            'whitespace' => [' 192.0.2.1'],
            'cidr not accepted as exact address' => ['192.0.2.0/24'],
        ];
    }

    #[DataProvider('invalidCidrs')]
    public function testRejectsMalformedCidrs(string $cidr): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->blockCidr($cidr);
    }

    public static function invalidCidrs(): array
    {
        return [
            'missing prefix' => ['192.0.2.0/'],
            'alphabetic prefix' => ['192.0.2.0/not-a-prefix'],
            'signed prefix' => ['192.0.2.0/+1'],
            'negative prefix' => ['192.0.2.0/-1'],
            'padded prefix' => ['192.0.2.0/ 1'],
            'ipv4 too large' => ['192.0.2.0/33'],
            'ipv6 too large' => ['2001:db8::/129'],
            'multiple slashes' => ['192.0.2.0/24/1'],
            'invalid address family input' => ['192.0.2.0/128'],
        ];
    }

    public function testValidZeroPrefixIsExplicitAndMatchesItsFamily(): void
    {
        self::assertTrue($this->manager->blockCidr('0.0.0.0/0'));
        self::assertTrue($this->manager->isBlocked('203.0.113.7'));
        self::assertFalse($this->manager->isBlocked('2001:db8::7'));
    }

    public function testExactAndCidrIdentitiesRemainSeparate(): void
    {
        self::assertTrue($this->manager->blockIp('192.0.2.0'));
        self::assertTrue($this->manager->blockCidr('192.0.2.0/32'));
        self::assertCount(2, $this->manager->listBlocks());
        self::assertTrue($this->manager->unblock('192.0.2.0/32'));
        self::assertSame('192.0.2.0', $this->manager->listBlocks()[0]->identity);
    }

    public function testDuplicatePreservesOriginalLifecycleAndMetadata(): void
    {
        $expires = new DateTimeImmutable('2026-12-05T10:00:00Z');
        self::assertTrue($this->manager->blockIp('192.0.2.30', $expires, 'first', ['source' => 'first-app']));
        self::assertFalse($this->manager->blockIp('192.0.2.30', null, 'second', ['source' => 'second-app']));

        $record = $this->manager->listBlocks()[0];
        self::assertSame('first', $record->reason);
        self::assertSame(['source' => 'first-app'], $record->source);
        self::assertSame($expires, $record->expiresAt);
        self::assertEquals($this->now, $record->createdAt);
    }

    public function testUnblockAndReblockStartsANewLifecycle(): void
    {
        self::assertTrue($this->manager->blockIp('192.0.2.40', null, 'first'));
        self::assertTrue($this->manager->unblock('192.0.2.40'));
        self::assertFalse($this->manager->unblock('192.0.2.40'));

        self::assertTrue($this->manager->blockIp('192.0.2.40', null, 'second'));
        self::assertSame('second', $this->manager->listBlocks()[0]->reason);
    }

    public function testExpirationIsExclusiveAtBoundaryAndDoesNotDeleteRecords(): void
    {
        $future = $this->now->modify('+1 second');
        $expired = $this->now->modify('-1 second');
        $boundary = $this->now;
        $this->manager->blockIp('192.0.2.50', $future);
        $this->manager->blockIp('192.0.2.51', $boundary);
        $this->manager->blockIp('192.0.2.52', $expired);

        self::assertTrue($this->manager->isBlocked('192.0.2.50'));
        self::assertFalse($this->manager->isBlocked('192.0.2.51'));
        self::assertFalse($this->manager->isBlocked('192.0.2.52'));
        self::assertCount(3, $this->manager->listBlocks());
    }

    public function testInvalidQueryDoesNotMatchAnyStoredRule(): void
    {
        $this->manager->blockCidr('0.0.0.0/0');
        self::assertFalse($this->manager->isBlocked('invalid address'));
    }

    public function testCustomStoreSatisfiesContractWithoutJsonInheritance(): void
    {
        self::assertInstanceOf(\Supamask\Contracts\BlockRecordStoreInterface::class, $this->store);
        self::assertNotInstanceOf(\Supamask\Security\JsonFileBlockRecordStore::class, $this->store);
        self::assertTrue($this->manager->blockIp('192.0.2.60'));
    }

    public function testInvalidStoredIdentityIsNotSilentlyDiscarded(): void
    {
        $this->store->add(new BlockRecord('not-an-ip', $this->now));

        $this->expectException(BlockRecordStoreException::class);
        $this->manager->listBlocks();
    }

    public function testRejectsNonFiniteSourceMetadata(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->blockIp('192.0.2.70', source: ['score' => INF]);
    }
}
