<?php

namespace Supamask\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Core\Config;
use Supamask\Core\Decision;
use Supamask\Core\Kernel;
use Supamask\Http\Request;
use Supamask\RequestResult;
use Supamask\Security\BlockRecord;
use Supamask\Security\IpIntelligence\IpIntelligenceProviderInterface;
use Supamask\Security\IpIntelligence\IpIntelligenceResult;
use Supamask\Supamask;

final class RequestResultIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER = [];
        $_POST = [];
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        $_POST = [];
        $_GET = [];
        parent::tearDown();
    }

    private function config(array $overrides = []): Config
    {
        return new Config(array_replace_recursive([
            'ip_blocking' => ['enabled' => false],
            'bot_blocking' => ['enabled' => false],
        ], $overrides));
    }

    private function request(array $server): Request
    {
        $_SERVER = $server + ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];
        return new Request();
    }

    public function testAllowedResultExposesTheResolvedIpAndSingleIntelligenceAssessment(): void
    {
        $_SERVER = [
            'REMOTE_ADDR' => '::ffff:198.51.100.25',
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/profile',
        ];
        $request = new class extends Request {
            public int $remoteAddressReads = 0;

            public function remoteAddress(): string
            {
                $this->remoteAddressReads++;
                return parent::remoteAddress();
            }
        };
        $provider = new class implements IpIntelligenceProviderInterface {
            public int $lookups = 0;
            public ?string $queriedIp = null;
            public ?IpIntelligenceResult $assessment = null;

            public function lookup(string $ip): IpIntelligenceResult
            {
                $this->lookups++;
                $this->queriedIp = $ip;
                return $this->assessment = new IpIntelligenceResult($ip, 'AS64500', 'Example Network');
            }
        };
        $kernel = new Kernel($this->config(['block_vpn' => true]), null, null, null, $provider);

        $outcome = $kernel->handleWithResult($request);
        $result = $outcome->requestResult();

        self::assertNull($outcome->response());
        self::assertInstanceOf(RequestResult::class, $result);
        self::assertSame(Decision::ALLOW, $result->decision());
        self::assertFalse($result->isTrustedRouteBypassed());
        self::assertSame('198.51.100.25', $result->clientIp());
        self::assertSame($result->clientIp(), $provider->queriedIp, 'The security lookup and public result use the same resolved IP.');
        self::assertSame($provider->assessment, $result->ipIntelligence());
        self::assertSame(
            ['ip', 'asn', 'organization', 'is_vpn', 'is_proxy', 'is_tor', 'is_relay'],
            array_keys($result->ipIntelligence()->toArray()),
            'The public assessment contains only provider-neutral result fields.',
        );
        self::assertArrayNotHasKey('token', $result->ipIntelligence()->toArray());
        self::assertArrayNotHasKey('endpoint', $result->ipIntelligence()->toArray());
        self::assertSame(1, $provider->lookups);
        self::assertSame(1, $request->remoteAddressReads, 'The client IP is resolved only once.');
    }

    public function testForwardedHeadersAreIgnoredForUntrustedPeers(): void
    {
        $request = $this->request([
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.77',
        ]);
        $kernel = new Kernel($this->config([
            'proxy' => ['enabled' => true, 'trusted' => ['10.0.0.0/8']],
        ]));

        $result = $kernel->handleWithResult($request)->requestResult();

        self::assertSame('203.0.113.10', $result?->clientIp());
    }

    public function testForwardedHeadersAreUsedOnlyForConfiguredProxyAndNormalizeIpv6(): void
    {
        $request = $this->request([
            'REMOTE_ADDR' => '::ffff:10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => '2001:db8::8, 10.0.0.1',
        ]);
        $kernel = new Kernel($this->config([
            'proxy' => ['enabled' => true, 'trusted' => ['10.0.0.0/8']],
        ]));

        $result = $kernel->handleWithResult($request)->requestResult();

        self::assertSame('2001:db8::8', $result?->clientIp());
    }

    public function testMissingIntelligenceDoesNotRemoveResolvedIp(): void
    {
        $request = $this->request(['REMOTE_ADDR' => '192.0.2.90']);
        $result = (new Kernel($this->config()))->handleWithResult($request)->requestResult();

        self::assertSame('192.0.2.90', $result?->clientIp());
        self::assertNull($result?->ipIntelligence());
        self::assertSame(Decision::ALLOW, $result?->decision());
    }

    public function testMalformedRemoteAddressIsNotExposedAsClientIp(): void
    {
        $request = $this->request(['REMOTE_ADDR' => 'not-an-ip']);
        $result = (new Kernel($this->config()))->handleWithResult($request)->requestResult();

        self::assertSame(Decision::ALLOW, $result?->decision());
        self::assertNull($result?->clientIp());
        self::assertFalse($result?->isTrustedRouteBypassed());
    }

    public function testMalformedRemoteAddressCannotMakeForwardedValuesTrusted(): void
    {
        $request = $this->request([
            'REMOTE_ADDR' => 'not-an-ip',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.77',
        ]);
        $kernel = new Kernel($this->config([
            'proxy' => ['enabled' => true, 'trusted' => ['0.0.0.0/0']],
        ]));

        $result = $kernel->handleWithResult($request)->requestResult();

        self::assertSame(Decision::ALLOW, $result?->decision());
        self::assertNull($result?->clientIp());
        self::assertFalse($result?->isTrustedRouteBypassed());
    }

    public function testMalformedForwardedAddressFallsBackToTheValidTrustedPeer(): void
    {
        $request = $this->request([
            'REMOTE_ADDR' => '10.0.0.10',
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip, unknown',
        ]);
        $kernel = new Kernel($this->config([
            'proxy' => ['enabled' => true, 'trusted' => ['10.0.0.0/8']],
        ]));

        $result = $kernel->handleWithResult($request)->requestResult();

        self::assertSame('10.0.0.10', $result?->clientIp());
    }

    public function testTrustedRouteResultIsDistinctAndContainsNoVettedContext(): void
    {
        $_SERVER = [
            'REMOTE_ADDR' => '192.0.2.22',
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/app-hook?x=1',
        ];
        $request = new class extends Request {
            public function remoteAddress(): string
            {
                throw new \RuntimeException('Trusted bypass must not resolve an IP.');
            }
        };
        $kernel = new Kernel($this->config([
            'trusted_routes' => [['path' => '/app-hook', 'methods' => ['POST']]],
        ]));

        $result = $kernel->handleWithResult($request)->requestResult();

        self::assertTrue($result?->isTrustedRouteBypassed());
        self::assertNull($result?->decision());
        self::assertNull($result?->clientIp());
        self::assertNull($result?->ipIntelligence());
    }

    public function testDeniedAndChallengedKernelOutcomesDoNotExposeAnApplicationResult(): void
    {
        $store = new class implements BlockRecordStoreInterface {
            public function all(): array
            {
                return [new BlockRecord('198.51.100.19', new DateTimeImmutable('now', new DateTimeZone('UTC')))];
            }
            public function add(BlockRecord $record): bool { return true; }
            public function remove(string $identity): bool { return true; }
        };
        $denied = new Kernel(new Config([
            'ip_blocking' => ['enabled' => true, 'antired' => false],
            'bot_blocking' => ['enabled' => false],
        ]), null, null, null, null, $store)->handleWithResult(
            $this->request(['REMOTE_ADDR' => '198.51.100.19']),
        );
        $challenged = new Kernel($this->config([
            'entry' => [
                'enabled' => true,
                'policy' => ['direct' => 'challenge'],
            ],
        ]))->handleWithResult($this->request(['REMOTE_ADDR' => '192.0.2.12']));

        self::assertNotNull($denied->response());
        self::assertNull($denied->requestResult());
        self::assertNotNull($challenged->response());
        self::assertNull($challenged->requestResult());
    }

    public function testBootWithResultKeepsBootVoidAndReturnsOnlyAllowedOrBypassedContext(): void
    {
        self::assertSame('void', (new \ReflectionMethod(Supamask::class, 'boot'))->getReturnType()?->getName());
        $_SERVER = ['REMOTE_ADDR' => '192.0.2.14', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];

        $result = Supamask::bootWithResult();

        self::assertSame(Decision::ALLOW, $result->decision());
        self::assertSame('192.0.2.14', $result->clientIp());
        self::assertFalse($result->isTrustedRouteBypassed());

        $_SERVER = ['REMOTE_ADDR' => '192.0.2.15', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook'];
        $bypass = Supamask::bootWithResult([
            'trusted_routes' => [['path' => '/hook', 'methods' => ['POST']]],
        ]);

        self::assertTrue($bypass->isTrustedRouteBypassed());
        self::assertNull($bypass->decision());
        self::assertNull($bypass->clientIp());
        self::assertNull($bypass->ipIntelligence());
    }

    public function testDenyAndChallengeResponsesTerminateBootBeforeApplicationCode(): void
    {
        $root = dirname(__DIR__, 2);
        $autoload = var_export($root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php', true);
        $recordTime = var_export('2026-01-01T00:00:00.000000Z', true);
        $denyScript = '$autoload=' . $autoload . '; require $autoload; '
            . '$_SERVER=["REMOTE_ADDR"=>"198.51.100.19","REQUEST_METHOD"=>"GET","REQUEST_URI"=>"/"]; '
            . '$store=new class implements \\Supamask\\Contracts\\BlockRecordStoreInterface {'
            . 'public function all(): array { return [new \\Supamask\\Security\\BlockRecord("198.51.100.19", new \\DateTimeImmutable(' . $recordTime . ', new \\DateTimeZone("UTC")))]; }'
            . 'public function add(\\Supamask\\Security\\BlockRecord $record): bool { return false; }'
            . 'public function remove(string $identity): bool { return false; }}; '
            . '\\Supamask\\Supamask::bootWithResult(["ip_blocking"=>["enabled"=>true,"antired"=>false],"bot_blocking"=>["enabled"=>false]],$store); '
            . 'echo "APPLICATION_CONTINUED";';
        $challengeScript = '$autoload=' . $autoload . '; require $autoload; '
            . '$_SERVER=["REMOTE_ADDR"=>"192.0.2.12","REQUEST_METHOD"=>"GET","REQUEST_URI"=>"/","HTTP_HOST"=>"localhost"]; '
            . '\\Supamask\\Supamask::bootWithResult(["ip_blocking"=>["enabled"=>false],"bot_blocking"=>["enabled"=>false],"entry"=>["enabled"=>true,"policy"=>["direct"=>"challenge"]]]); '
            . 'echo "APPLICATION_CONTINUED";';

        [$denyOutput, $denyExit] = $this->runPhp($denyScript, $root);
        [$challengeOutput, $challengeExit] = $this->runPhp($challengeScript, $root);

        self::assertSame(0, $denyExit);
        self::assertStringNotContainsString('APPLICATION_CONTINUED', $denyOutput);
        self::assertSame(0, $challengeExit);
        self::assertStringNotContainsString('APPLICATION_CONTINUED', $challengeOutput);
    }

    /** @return array{string,int} */
    private function runPhp(string $script, string $workingDirectory): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workingDirectory,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process, 'Could not start isolated PHP process.');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame('', trim((string) $stderr));

        return [(string) $stdout, $exitCode];
    }
}
