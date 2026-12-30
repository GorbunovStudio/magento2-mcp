<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\OAuth;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Controller\OAuth\Token;
use Magebit\Mcp\Exception\OAuthException;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Auth\TokenHasher;
use Magebit\Mcp\Model\Http\CorsResponder;
use Magebit\Mcp\Model\OAuth\AccessTokenIssuer;
use Magebit\Mcp\Model\OAuth\AuthCode;
use Magebit\Mcp\Model\OAuth\AuthCodeRepository;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\OAuth\IssuedTokenPair;
use Magebit\Mcp\Model\OAuth\OAuthErrorResponse;
use Magebit\Mcp\Model\OAuth\PkceVerifier;
use Magebit\Mcp\Model\OAuth\RefreshTokenRotator;
use Magebit\Mcp\Model\Url\PublicUrlBuilder;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Client authentication, the `resource` check and the write flag of the token endpoint.
 */
class TokenEndpointTest extends TestCase
{
    private const RESOURCE = 'https://example.com/mcp';

    /**
     * @phpstan-var AccessTokenIssuer&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AccessTokenIssuer&MockObject $issuer;

    /**
     * @phpstan-var RefreshTokenRotator&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private RefreshTokenRotator&MockObject $rotator;

    /**
     * @phpstan-var OAuthErrorResponse&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private OAuthErrorResponse&MockObject $errorResponse;

    protected function setUp(): void
    {
        $this->issuer = $this->createMock(AccessTokenIssuer::class);
        $this->rotator = $this->createMock(RefreshTokenRotator::class);
        $this->errorResponse = $this->createMock(OAuthErrorResponse::class);
    }

    public function testPublicClientExchangesACodeWithoutASecret(): void
    {
        $this->issuer->expects(self::once())->method('issue')->willReturn($this->pair());

        $this->token($this->codeExchange(), '')->execute();
    }

    public function testPublicClientRefreshesWithoutASecret(): void
    {
        $this->rotator->expects(self::once())->method('rotate')->with('the-refresh', 7)->willReturn($this->pair());

        $this->token(['grant_type' => 'refresh_token', 'client_id' => 'client-id', 'refresh_token' => 'the-refresh'], '')
            ->execute();
    }

    public function testConfidentialClientWithoutItsSecretIsRefused(): void
    {
        $this->issuer->expects(self::never())->method('issue');
        $this->expectOAuthError('invalid_client');

        $this->token($this->codeExchange(), 'hash:secret')->execute();
    }

    public function testConfidentialClientWithItsSecretIsServed(): void
    {
        $this->issuer->expects(self::once())->method('issue')->willReturn($this->pair());

        $this->token($this->codeExchange() + ['client_secret' => 'secret'], 'hash:secret')->execute();
    }

    public function testConfidentialClientWithAWrongSecretIsRefused(): void
    {
        $this->issuer->expects(self::never())->method('issue');
        $this->expectOAuthError('invalid_client');

        $this->token($this->codeExchange() + ['client_secret' => 'wrong'], 'hash:secret')->execute();
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: bool}>
     */
    public static function resourceProvider(): array
    {
        return [
            'no resource' => [[], true],
            'this server' => [['resource' => self::RESOURCE], true],
            'trailing slash' => [['resource' => self::RESOURCE . '/'], true],
            'another server' => [['resource' => 'https://other.example/mcp'], false],
            'another path' => [['resource' => 'https://example.com/other'], false],
        ];
    }

    /**
     * @param array<string, string> $extra
     * @param bool $accepted
     * @return void
     */
    #[DataProvider('resourceProvider')]
    public function testResourceMustBeThisServer(array $extra, bool $accepted): void
    {
        if ($accepted) {
            $this->issuer->expects(self::once())->method('issue')->willReturn($this->pair());
        } else {
            $this->issuer->expects(self::never())->method('issue');
            $this->expectOAuthError('invalid_target');
        }

        $this->token($this->codeExchange() + $extra, '')->execute();
    }

    public function testResourceIsCheckedForTheRefreshGrantToo(): void
    {
        $this->rotator->expects(self::never())->method('rotate');
        $this->expectOAuthError('invalid_target');

        $this->token([
            'grant_type' => 'refresh_token',
            'client_id' => 'client-id',
            'refresh_token' => 'the-refresh',
            'resource' => 'https://other.example/mcp',
        ], '')->execute();
    }

    public function testCodeExchangeWithAnotherPortIsRefused(): void
    {
        $this->issuer->expects(self::never())->method('issue');
        $this->expectOAuthError('invalid_grant');

        $params = ['redirect_uri' => 'http://127.0.0.1:49153/callback'] + $this->codeExchange();
        $this->token($params, '', 'http://127.0.0.1:49152/callback')->execute();
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function writeFlagProvider(): array
    {
        return [
            'changes allowed' => ['mcp:read mcp:write', true],
            'read only' => ['mcp:read', false],
        ];
    }

    /**
     * The flag is the consent's changes choice, whichever tools the code grants.
     *
     * @param string $scope
     * @param bool $expectedWrites
     * @return void
     */
    #[DataProvider('writeFlagProvider')]
    public function testWriteFlagFollowsTheScopeOfTheCodeNotItsTools(string $scope, bool $expectedWrites): void
    {
        $this->issuer->expects(self::once())->method('issue')->with(
            7,
            'Claude',
            42,
            $expectedWrites,
            ['system.whoami']
        )->willReturn($this->pair());

        $this->token($this->codeExchange(), '', 'https://client.example/cb', $scope, ['system.whoami'])->execute();
    }

    public function testWildcardGrantIssuesAllToolsWithTheChangesChoice(): void
    {
        $this->issuer->expects(self::once())->method('issue')->with(7, 'Claude', 42, true, null)
            ->willReturn($this->pair());

        $this->token($this->codeExchange(), '', 'https://client.example/cb', 'mcp:read mcp:write', ['*'])->execute();
    }

    public function testTheTokenGetsTheApprovalMethodOfTheCode(): void
    {
        $this->issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, false, ['sales.order.get'], null, ApprovalMethod::CHAT)
            ->willReturn($this->pair());

        $this->token($this->codeExchange(), '', approvalMethod: ApprovalMethod::CHAT)->execute();
    }

    /**
     * @param string $error
     * @return void
     */
    private function expectOAuthError(string $error): void
    {
        $this->errorResponse->expects(self::once())->method('emit')->with(
            self::anything(),
            self::callback(static fn (OAuthException $e): bool => $e->oauthError === $error)
        );
    }

    /**
     * @return array<string, string>
     */
    private function codeExchange(): array
    {
        return [
            'grant_type' => 'authorization_code',
            'client_id' => 'client-id',
            'code' => 'the-code',
            'code_verifier' => 'verifier',
            'redirect_uri' => 'https://client.example/cb',
        ];
    }

    /**
     * @param array<string, string> $params Form body of the request.
     * @param string $secretHash The client's stored secret hash; empty for a public client.
     * @param string $codeRedirectUri The redirect URI stored on the authorization code.
     * @param string $codeScope
     * @param array<int, string> $codeTools
     * @param ApprovalMethod $approvalMethod
     * @return Token
     */
    private function token(
        array $params,
        string $secretHash,
        string $codeRedirectUri = 'https://client.example/cb',
        string $codeScope = 'mcp:read',
        array $codeTools = ['sales.order.get'],
        ApprovalMethod $approvalMethod = ApprovalMethod::PAGE
    ): Token {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getHeader')->willReturn(false);
        $request->method('getPost')->willReturnCallback(static fn (string $name): ?string => $params[$name] ?? null);

        $client = $this->createMock(Client::class);
        $client->method('getId')->willReturn(7);
        $client->method('getName')->willReturn('Claude');
        $client->method('isDisabled')->willReturn(false);
        $client->method('getClientSecretHash')->willReturn($secretHash);
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('getByClientId')->with('client-id')->willReturn($client);

        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturnCallback(static fn (string $plain): string => 'hash:' . $plain);

        $authCode = $this->createMock(AuthCode::class);
        $authCode->method('getId')->willReturn(5);
        $authCode->method('getOAuthClientId')->willReturn(7);
        $authCode->method('getAdminUserId')->willReturn(42);
        $authCode->method('isValid')->willReturn(true);
        $authCode->method('getRedirectUri')->willReturn($codeRedirectUri);
        $authCode->method('getCodeChallenge')->willReturn('challenge');
        $authCode->method('getCodeChallengeMethod')->willReturn('S256');
        $authCode->method('getScope')->willReturn($codeScope);
        $authCode->method('getGrantedTools')->willReturn($codeTools);
        $authCode->method('getApprovalMethod')->willReturn($approvalMethod);
        $codes = $this->createMock(AuthCodeRepository::class);
        $codes->method('getByHash')->with('hash:the-code')->willReturn($authCode);
        $codes->method('markUsed')->with(5)->willReturn(true);

        $pkce = $this->createMock(PkceVerifier::class);
        $pkce->method('verify')->willReturn(true);

        $urlBuilder = $this->createMock(PublicUrlBuilder::class);
        $urlBuilder->method('getResourceUrl')->willReturn(self::RESOURCE);

        return new Token(
            $request,
            $this->createMock(HttpResponse::class),
            $clients,
            $codes,
            $hasher,
            $pkce,
            $this->issuer,
            $this->rotator,
            $this->errorResponse,
            $this->createMock(CorsResponder::class),
            $urlBuilder,
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * @return IssuedTokenPair
     */
    private function pair(): IssuedTokenPair
    {
        return new IssuedTokenPair(
            accessToken: 'access',
            accessTokenId: 100,
            expiresIn: 3600,
            refreshToken: 'refresh',
            refreshTokenId: 34,
            grantedScope: 'mcp:read'
        );
    }
}
