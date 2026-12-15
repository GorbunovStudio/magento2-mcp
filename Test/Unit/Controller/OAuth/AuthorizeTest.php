<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\OAuth;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Controller\OAuth\Authorize;
use Magebit\Mcp\Model\Auth\TokenGenerator;
use Magebit\Mcp\Model\OAuth\AuthorizeHandoffStorage;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\OAuth\InlineErrorRenderer;
use Magebit\Mcp\Model\OAuth\RedirectUriValidator;
use Magebit\Mcp\Model\OAuth\ScopeValidator;
use Magebit\Mcp\Model\Url\PublicUrlBuilder;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The public authorization endpoint: the `resource` check, and `iss` on the error redirect.
 */
class AuthorizeTest extends TestCase
{
    private const REDIRECT_URI = 'https://client.example/cb';
    private const RESOURCE = 'https://example.com/mcp';

    /**
     * @phpstan-var AuthorizeHandoffStorage&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AuthorizeHandoffStorage&MockObject $handoff;

    private string $location = '';

    protected function setUp(): void
    {
        $this->handoff = $this->createMock(AuthorizeHandoffStorage::class);
        $this->location = '';
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function foreignResourceProvider(): array
    {
        return [
            'another server' => [['resource' => 'https://other.example/mcp']],
            'another path' => [['resource' => 'https://example.com/other']],
        ];
    }

    /**
     * @param array<string, string> $extra
     * @return void
     */
    #[DataProvider('foreignResourceProvider')]
    public function testAnotherResourceRedirectsWithInvalidTargetStateAndIssuer(array $extra): void
    {
        $this->handoff->expects(self::never())->method('store');

        $this->authorize($extra);

        parse_str((string) parse_url($this->location, PHP_URL_QUERY), $query);
        self::assertStringStartsWith(self::REDIRECT_URI . '?', $this->location);
        self::assertSame('invalid_target', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame(self::RESOURCE, $query['iss']);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function thisServerProvider(): array
    {
        return [
            'no resource' => [[]],
            'this server' => [['resource' => self::RESOURCE]],
            'trailing slash' => [['resource' => self::RESOURCE . '/']],
        ];
    }

    /**
     * @param array<string, string> $extra
     * @return void
     */
    #[DataProvider('thisServerProvider')]
    public function testThisServerProceedsToTheConsentPage(array $extra): void
    {
        $this->handoff->expects(self::once())->method('store');

        $this->authorize($extra);

        self::assertStringStartsWith('https://example.com/admin/', $this->location);
    }

    public function testProtocolErrorRedirectCarriesIssuerAndState(): void
    {
        $this->handoff->expects(self::never())->method('store');

        $this->authorize(['response_type' => 'token']);

        parse_str((string) parse_url($this->location, PHP_URL_QUERY), $query);
        self::assertSame('unsupported_response_type', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame(self::RESOURCE, $query['iss']);
    }

    /**
     * @param array<string, string> $extra
     * @return void
     */
    private function authorize(array $extra): void
    {
        $params = $extra + [
            'client_id' => 'client-id',
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'xyz',
            'code_challenge' => 'challenge',
            'code_challenge_method' => 'S256',
            'response_type' => 'code',
        ];
        $request = $this->createMock(HttpRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name): ?string => $params[$name] ?? null
        );
        $response = $this->createMock(HttpResponse::class);
        $response->method('setHeader')->willReturnCallback(
            function (string $name, string $value) use ($response): HttpResponse {
                if ($name === 'Location') {
                    $this->location = $value;
                }
                return $response;
            }
        );

        $client = $this->createMock(Client::class);
        $client->method('isDisabled')->willReturn(false);
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('getByClientId')->willReturn($client);
        $redirectValidator = $this->createMock(RedirectUriValidator::class);
        $redirectValidator->method('isAllowed')->willReturn(true);
        $tokens = $this->createMock(TokenGenerator::class);
        $tokens->method('generate')->willReturn('nonce');
        $backendUrl = $this->createMock(BackendUrl::class);
        $backendUrl->method('getUrl')->willReturn('https://example.com/admin/magebit_mcp/oauth/authorize/h/nonce');
        $urlBuilder = $this->createMock(PublicUrlBuilder::class);
        $urlBuilder->method('getResourceUrl')->willReturn(self::RESOURCE);
        $urlBuilder->method('getIssuerUrl')->willReturn(self::RESOURCE);

        (new Authorize(
            $request,
            $response,
            $clients,
            $redirectValidator,
            $this->handoff,
            $tokens,
            $backendUrl,
            new ScopeValidator(),
            $this->createMock(InlineErrorRenderer::class),
            $urlBuilder,
            $this->createMock(LoggerInterface::class)
        ))->execute();
    }
}
