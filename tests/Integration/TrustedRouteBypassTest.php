<?php

namespace Supamask\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Core\Config;
use Supamask\Core\Kernel;
use Supamask\Http\Request;
use Supamask\Security\BlockRecord;
use Supamask\Security\IpIntelligence\IpIntelligenceProviderInterface;
use Supamask\Security\IpIntelligence\IpIntelligenceResult;
use Supamask\Supamask;

final class TrustedRouteBypassTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        $_POST = [];
        parent::tearDown();
    }

    public function testTrustedRouteBypassesPipelineBeforeIpResolutionStorageAndIntelligence(): void
    {
        $store = new class implements BlockRecordStoreInterface {
            public int $reads = 0;
            public function all(): array { $this->reads++; return []; }
            public function add(BlockRecord $record): bool { return false; }
            public function remove(string $identity): bool { return false; }
        };
        $provider = new class implements IpIntelligenceProviderInterface {
            public int $lookups = 0;
            public function lookup(string $ip): IpIntelligenceResult
            {
                $this->lookups++;
                return new IpIntelligenceResult($ip, isVpn: true);
            }
        };

        $_SERVER = [
            'REQUEST_URI' => '/internal/hook?route=/other',
            'REQUEST_METHOD' => 'POST',
        ];
        $_POST = ['payload' => 'untouched'];
        $request = new class extends Request {
            public function remoteAddress(): string
            {
                throw new \RuntimeException('Client IP resolution must not run for a trusted route.');
            }
        };

        $kernel = new class(new Config([
            'trusted_routes' => [['path' => '/internal/hook', 'methods' => ['POST']]],
            'ip_blocking' => ['enabled' => true, 'antired' => true],
            'bot_blocking' => ['enabled' => true],
            'block_vpn' => true,
        ]), $store, $provider) extends Kernel {
            public function __construct(Config $config, BlockRecordStoreInterface $store, IpIntelligenceProviderInterface $provider)
            {
                parent::__construct($config, null, null, null, $provider, $store);
                $this->antiRedPath = __DIR__ . '/missing-antired-data.php';
            }
        };

        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            self::assertNull($kernel->handle($request), 'A bypass must return no response and let the application continue.');
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $store->reads);
        self::assertSame(0, $provider->lookups);
        self::assertSame('POST', $request->method());
        self::assertSame('/internal/hook?route=/other', $request->uri());
        self::assertSame('untouched', $request->input('payload'));
    }

    public function testTrustedRouteIsCheckedBeforeChallengeProcessing(): void
    {
        $_SERVER = [
            'REQUEST_URI' => '/_supamask/challenge/abcdef123456',
            'REQUEST_METHOD' => 'GET',
        ];
        $kernel = new Kernel(new Config([
            'trusted_routes' => [['path' => '/_supamask/challenge/abcdef123456', 'methods' => ['GET']]],
            'ip_blocking' => ['enabled' => false],
            'bot_blocking' => ['enabled' => false],
        ]));

        self::assertNull($kernel->handle(new Request()));
    }

    public function testWrongMethodOrPrefixStillRunsNormalPersistentStoreCheck(): void
    {
        $store = new class implements BlockRecordStoreInterface {
            public int $reads = 0;
            public function all(): array { $this->reads++; return []; }
            public function add(BlockRecord $record): bool { return false; }
            public function remove(string $identity): bool { return false; }
        };
        $kernel = new Kernel(new Config([
            'trusted_routes' => [['path' => '/internal/hook', 'methods' => ['POST']]],
            'ip_blocking' => ['enabled' => true, 'antired' => false],
            'bot_blocking' => ['enabled' => false],
        ]), null, null, null, null, $store);

        foreach ([['/internal/hook', 'GET'], ['/internal/hook/extra', 'POST']] as [$uri, $method]) {
            $_SERVER = ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '198.51.100.10'];
            self::assertNull($kernel->handle(new Request()));
        }

        self::assertSame(2, $store->reads);
    }

    public function testCallerControlledSignalsCannotActivateBypass(): void
    {
        $store = new class implements BlockRecordStoreInterface {
            public int $reads = 0;
            public function all(): array { $this->reads++; return []; }
            public function add(BlockRecord $record): bool { return false; }
            public function remove(string $identity): bool { return false; }
        };
        $kernel = new Kernel(new Config([
            'trusted_routes' => [['path' => '/internal/hook', 'methods' => ['POST']]],
            'ip_blocking' => ['enabled' => true, 'antired' => false],
            'bot_blocking' => ['enabled' => false],
            'block_referrers' => false,
        ]), null, null, null, null, $store);

        $_SERVER = [
            'REQUEST_URI' => '/ordinary',
            'REQUEST_METHOD' => 'GET',
            'REMOTE_ADDR' => '198.51.100.11',
            'HTTP_X_TRUSTED_WEBHOOK' => '1',
            'HTTP_X_FORWARDED_URI' => '/internal/hook',
            'HTTP_REFERER' => '/internal/hook',
            'HTTP_USER_AGENT' => '/internal/hook',
            'HTTP_COOKIE' => 'trusted=/internal/hook',
        ];
        $_GET = ['trusted' => '/internal/hook'];
        self::assertNull($kernel->handle(new Request()));
        self::assertSame(1, $store->reads, 'Normal security pipeline should still run for non-matching requests.');
        unset($_GET);
    }

    public function testSupamaskBootReturnsToApplicationWithoutOutputOrExit(): void
    {
        $store = new class implements BlockRecordStoreInterface {
            public int $reads = 0;
            public function all(): array { $this->reads++; return []; }
            public function add(BlockRecord $record): bool { return false; }
            public function remove(string $identity): bool { return false; }
        };
        $_SERVER = ['REQUEST_URI' => '/app-hook', 'REQUEST_METHOD' => 'POST'];
        $_POST = ['raw_payload' => 'application data'];

        ob_start();
        Supamask::boot([
            'trusted_routes' => [['path' => '/app-hook', 'methods' => ['POST']]],
            'block_vpn' => true,
            'ip_blocking' => ['enabled' => true],
        ], $store);
        echo 'application-continued';
        $output = ob_get_clean();

        self::assertSame('application-continued', $output);
        self::assertSame(0, $store->reads);
        self::assertSame('application data', $_POST['raw_payload']);
        self::assertSame('/app-hook', $_SERVER['REQUEST_URI']);
    }
}
