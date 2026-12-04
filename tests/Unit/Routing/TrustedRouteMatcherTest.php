<?php

namespace Supamask\Tests\Unit\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Supamask\Routing\TrustedRouteMatcher;
use Supamask\Http\Request;

final class TrustedRouteMatcherTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SERVER = [];
        parent::tearDown();
    }

    public function testExactPathAndConfiguredMethodMatch(): void
    {
        self::assertTrue($this->matcher()->matches($this->request('/service/webhook', 'POST')));
        self::assertFalse($this->matcher()->matches($this->request('/service/webhook', 'GET')));
    }

    public function testMethodComparisonIsCaseNormalizedAndOnlyExplicitMethodsMatch(): void
    {
        $matcher = new TrustedRouteMatcher([['path' => '/hook', 'methods' => ['post', 'PUT']]]);
        self::assertTrue($matcher->matches($this->request('/hook', 'POST')));
        self::assertTrue($matcher->matches($this->request('/hook', 'put')));
        foreach (['GET', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            self::assertFalse($matcher->matches($this->request('/hook', $method)));
        }
    }

    public function testPathMatchIsExactAndTrailingOrRepeatedSlashesAreNotNormalized(): void
    {
        $matcher = $this->matcher();
        foreach (['/service/webhook/', '/service/webhook/extra', '/service//webhook', '/service'] as $path) {
            self::assertFalse($matcher->matches($this->request($path, 'POST')), $path);
        }

        $explicitRepeatedSlash = new TrustedRouteMatcher([['path' => '/service//webhook', 'methods' => ['POST']]]);
        self::assertTrue($explicitRepeatedSlash->matches($this->request('/service//webhook', 'POST')));
    }

    public function testQueryDoesNotAffectRouteIdentity(): void
    {
        self::assertTrue($this->matcher()->matches($this->request('/service/webhook?next=/other&x=1', 'POST')));
        self::assertFalse($this->matcher()->matches($this->request('/service/webhook-extra?x=1', 'POST')));
    }

    public function testEncodedPathCharactersAreComparedByteForByteAndSeparatorsAreNotDecoded(): void
    {
        $matcher = new TrustedRouteMatcher([['path' => '/caf%C3%A9/a%2Fb', 'methods' => ['POST']]]);
        self::assertTrue($matcher->matches($this->request('/caf%C3%A9/a%2Fb', 'POST')));
        self::assertFalse($matcher->matches($this->request('/caf%C3%A9/a/b', 'POST')));
        self::assertFalse($matcher->matches($this->request('/caf%c3%a9/a%2fb', 'POST')));
        self::assertFalse($matcher->matches($this->request('/caf%C3%A9/a%2G', 'POST')));
    }

    public function testMissingEmptyOrMalformedRequestMetadataNeverMatches(): void
    {
        $matcher = $this->matcher();
        self::assertFalse($matcher->matches($this->request(null, 'POST')));
        self::assertFalse($matcher->matches($this->request('/service/webhook', null)));
        self::assertFalse($matcher->matches($this->request('', 'POST')));
        self::assertFalse($matcher->matches($this->request('/service/webhook', '')));
        self::assertFalse($matcher->matches($this->request('//service/webhook', 'POST')));
        self::assertFalse($matcher->matches($this->request('https://example.test/service/webhook', 'POST')));
        self::assertFalse($matcher->matches($this->request('/service/%GG', 'POST')));
    }

    #[DataProvider('invalidConfigurations')]
    public function testMalformedConfigurationIsRejected(mixed $configuration): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TrustedRouteMatcher($configuration);
    }

    public static function invalidConfigurations(): array
    {
        return [
            'not a list' => ['bad'],
            'associative outer array' => [['hook' => ['path' => '/hook', 'methods' => ['POST']]]],
            'route scalar' => [[true]],
            'missing methods' => [[['path' => '/hook']]],
            'extra key' => [[['path' => '/hook', 'methods' => ['POST'], 'enabled' => true]]],
            'non string path' => [[['path' => 7, 'methods' => ['POST']]]],
            'empty path' => [[['path' => '', 'methods' => ['POST']]]],
            'relative path' => [[['path' => 'hook', 'methods' => ['POST']]]],
            'absolute url' => [[['path' => 'https://example.test/hook', 'methods' => ['POST']]]],
            'query in path' => [[['path' => '/hook?x=1', 'methods' => ['POST']]]],
            'fragment in path' => [[['path' => '/hook#fragment', 'methods' => ['POST']]]],
            'wildcard path' => [[['path' => '/hook/*', 'methods' => ['POST']]]],
            'malformed encoding' => [[['path' => '/hook/%G0', 'methods' => ['POST']]]],
            'dot segment' => [[['path' => '/hook/../other', 'methods' => ['POST']]]],
            'empty methods' => [[['path' => '/hook', 'methods' => []]]],
            'non string method' => [[['path' => '/hook', 'methods' => [7]]]],
            'empty method' => [[['path' => '/hook', 'methods' => ['']]]],
            'wildcard method' => [[['path' => '/hook', 'methods' => ['*']]]],
            'malformed method' => [[['path' => '/hook', 'methods' => ['POST\r']]]],
        ];
    }

    public function testEmptyListPreservesNoRouteBehavior(): void
    {
        self::assertFalse((new TrustedRouteMatcher([]))->matches($this->request('/anything', 'POST')));
    }

    private function matcher(): TrustedRouteMatcher
    {
        return new TrustedRouteMatcher([['path' => '/service/webhook', 'methods' => ['POST']]]);
    }

    private function request(?string $target, ?string $method): Request
    {
        $_SERVER = [];
        if ($target !== null) {
            $_SERVER['REQUEST_URI'] = $target;
        }
        if ($method !== null) {
            $_SERVER['REQUEST_METHOD'] = $method;
        }
        return new Request();
    }
}
