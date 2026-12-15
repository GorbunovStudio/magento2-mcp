<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\OAuth;

use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\RedirectUriValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RedirectUriValidatorTest extends TestCase
{
    public function testExactMatchPasses(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn(['https://example.com/cb']);
        self::assertTrue((new RedirectUriValidator())->isAllowed($client, 'https://example.com/cb'));
    }

    public function testTrailingSlashMismatchFails(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn(['https://example.com/cb']);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, 'https://example.com/cb/'));
    }

    public function testQueryDecorationIsRejected(): void
    {
        // OAuth 2.1 §4.1.3: byte-exact match. A request that decorates the registered
        // URI with extra query params is rejected (registered URIs cannot themselves
        // carry `?` per ClientCredentialIssuer::assertRedirectUriValid).
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn(['https://example.com/cb']);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, 'https://example.com/cb?extra=1'));
    }

    public function testFragmentDecorationIsRejected(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn(['https://example.com/cb']);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, 'https://example.com/cb#token=x'));
    }

    public function testHostMismatchFails(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn(['https://example.com/cb']);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, 'https://attacker.com/cb'));
    }

    public function testSchemeMismatchFails(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn(['https://example.com/cb']);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, 'http://example.com/cb'));
    }

    public function testMatchesAnyEntryInAllowlist(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn([
            'https://prod.example.com/cb',
            'https://staging.example.com/cb',
        ]);
        self::assertTrue((new RedirectUriValidator())->isAllowed($client, 'https://staging.example.com/cb'));
    }

    public function testEmptyAllowlistRejectsEverything(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn([]);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, 'https://example.com/cb'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedLoopbackProvider(): array
    {
        return [
            'free port' => ['http://127.0.0.1/callback', 'http://127.0.0.1:49152/callback'],
            'registered port replaced' => ['http://localhost:3000/callback', 'http://localhost:51000/callback'],
            'host only' => ['http://127.0.0.1', 'http://127.0.0.1:8080'],
            'highest port' => ['http://127.0.0.1/callback', 'http://127.0.0.1:65535/callback'],
            'localhost' => ['http://localhost/cb', 'http://localhost:1/cb'],
        ];
    }

    #[DataProvider('acceptedLoopbackProvider')]
    public function testLoopbackRegistrationAcceptsAnyPort(string $registered, string $requested): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn([$registered]);
        self::assertTrue((new RedirectUriValidator())->isAllowed($client, $requested));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedLoopbackProvider(): array
    {
        $registered = 'http://127.0.0.1/callback';
        return [
            'no port' => [$registered, 'http://127.0.0.1/callback'],
            'backslash trick' => [$registered, 'http://attacker.example\\@127.0.0.1:49152/callback'],
            'userinfo' => [$registered, 'http://user@127.0.0.1:49152/callback'],
            'other loopback address' => [$registered, 'http://127.0.0.2:49152/callback'],
            'other path' => [$registered, 'http://127.0.0.1:49152/other'],
            'query' => [$registered, 'http://127.0.0.1:49152/callback?x=1'],
            'fragment' => [$registered, 'http://127.0.0.1:49152/callback#x'],
            'port zero' => [$registered, 'http://127.0.0.1:0/callback'],
            'port too high' => [$registered, 'http://127.0.0.1:65536/callback'],
            'leading zero' => [$registered, 'http://127.0.0.1:049152/callback'],
            'other loopback host' => [$registered, 'http://localhost:49152/callback'],
            'https scheme' => [$registered, 'https://127.0.0.1:49152/callback'],
            'host suffix' => ['http://localhost/callback', 'http://localhost.evil.example:1234/callback'],
            'non-loopback with port' => [
                'https://claude.ai/api/mcp/auth_callback',
                'https://claude.ai:8443/api/mcp/auth_callback',
            ],
        ];
    }

    #[DataProvider('refusedLoopbackProvider')]
    public function testLoopbackLookalikesAreRefused(string $registered, string $requested): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getRedirectUris')->willReturn([$registered]);
        self::assertFalse((new RedirectUriValidator())->isAllowed($client, $requested));
    }
}
